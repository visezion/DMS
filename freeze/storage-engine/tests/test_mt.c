/*
 * Multithreaded stress tests (Windows threads are used by the harness only).
 *
 * Test A  "sector tags": 8 writers, each owning ONE sector index inside every
 *         4 KiB block, hammer random blocks with 512-byte partial writes while
 *         readers read multi-block ranges.  Different writers therefore keep
 *         read-modify-writing the SAME blocks.  Catches lost updates (a stale
 *         base copy overwriting a neighbour's sector), torn sectors, a sector
 *         going backwards in time and a sector reverting to the baseline.
 * Test B  "uniform blocks": whole-block writers, multi-block writers and
 *         discarders race with readers that insist every block is either the
 *         baseline or one writer's complete block (no torn reads of a block
 *         being rewritten or dropped), and finally that the redirected-block
 *         map and the data agree.
 */
#include <stdlib.h>
#include <string.h>

#include "test_model.h"

#define NB_A 256u
#define NB_B 128u
#define BLK 4096u
#define SEC 512u

/* ---- tagged payloads ----------------------------------------------------- */

static uint64_t mix(uint64_t x)
{
    x += 0x9E3779B97F4A7C15ull;
    x = (x ^ (x >> 30)) * 0xBF58476D1CE4E5B9ull;
    x = (x ^ (x >> 27)) * 0x94D049BB133111EBull;
    return x ^ (x >> 31);
}

static void put32(uint8_t *p, uint32_t v)
{
    p[0] = (uint8_t)v;
    p[1] = (uint8_t)(v >> 8);
    p[2] = (uint8_t)(v >> 16);
    p[3] = (uint8_t)(v >> 24);
}

static uint32_t get32(const uint8_t *p)
{
    return (uint32_t)p[0] | ((uint32_t)p[1] << 8) | ((uint32_t)p[2] << 16) | ((uint32_t)p[3] << 24);
}

static uint64_t get64(const uint8_t *p)
{
    return (uint64_t)get32(p) | ((uint64_t)get32(p + 4) << 32);
}

/* 512-byte sector: magic, block, who, seq, then a stream derived from all three. */
static void make_sector(uint8_t *out, uint32_t block, uint32_t who, uint64_t seq)
{
    uint64_t h = mix(((uint64_t)block << 40) ^ ((uint64_t)who << 24) ^ seq);
    uint32_t i;

    put32(out, 0x54414753u);
    put32(out + 4, block);
    put32(out + 8, who);
    put32(out + 12, (uint32_t)seq);
    put32(out + 16, (uint32_t)(seq >> 32));
    for (i = 20; i + 8 <= SEC; i += 8) {
        uint64_t v = mix(h + i);
        put32(out + i, (uint32_t)v);
        put32(out + i + 4, (uint32_t)(v >> 32));
    }
    for (; i < SEC; i++) {
        out[i] = (uint8_t)(h >> ((i & 7u) * 8u));
    }
}

/* Returns 1 and the tag fields if `sec` is a perfectly formed tagged sector. */
static int parse_sector(const uint8_t *sec, uint32_t *block, uint32_t *who, uint64_t *seq)
{
    uint8_t expect[SEC];

    if (get32(sec) != 0x54414753u) {
        return 0;
    }
    *block = get32(sec + 4);
    *who = get32(sec + 8);
    *seq = get64(sec + 12);
    make_sector(expect, *block, *who, *seq);
    return memcmp(expect, sec, SEC) == 0;
}

#define TH_FAIL(...) tf_thread_fail(__FILE__, __LINE__, __VA_ARGS__)

/* ---- shared worker plumbing ---------------------------------------------- */

typedef struct mt_ctx {
    rig *r;
    uint32_t nblocks;
    volatile LONG stop;
    volatile LONG running_writers;
} mt_ctx;

typedef struct mt_worker {
    mt_ctx *ctx;
    int id;
    uint64_t seed;
    int iters;
    uint64_t *last_seq; /* writers: per block */
    uint64_t *seen;     /* readers: per block/sector */
    uint64_t ops;
} mt_worker;

static int wait_all(HANDLE *h, int n, DWORD ms)
{
    return WaitForMultipleObjects((DWORD)n, h, TRUE, ms) != WAIT_TIMEOUT;
}

/* A deadlock must fail loudly instead of hanging the build. */
static void join_or_die(HANDLE *h, int n, const char *what)
{
    if (!wait_all(h, n, 240000)) {
        printf("\n    FATAL: %s did not finish within 240 s: deadlock or livelock\n", what);
        fflush(stdout);
        ExitProcess(3);
    }
    tp_thread_join_all(h, n);
}

/* ---- Test A: sector tags --------------------------------------------------- */

static unsigned __stdcall a_writer(void *arg)
{
    mt_worker *w = (mt_worker *)arg;
    rig *r = w->ctx->r;
    tf_rng rng;
    uint8_t sec[SEC];
    int i;

    tf_rng_seed(&rng, w->seed);
    for (i = 0; i < w->iters; i++) {
        uint32_t b = (uint32_t)tf_rng_below(&rng, NB_A);
        uint64_t seq = ++w->last_seq[b];
        dmsfz_status st;

        make_sector(sec, b, (uint32_t)w->id, seq);
        st = dmsfz_engine_write(r->engine, (uint64_t)b * BLK + (uint64_t)w->id * SEC, sec, SEC);
        if (st != DMSFZ_STATUS_OK) {
            TH_FAIL("writer %d: write failed: %s", w->id, dmsfz_status_string(st));
            break;
        }
        w->ops++;
    }
    InterlockedDecrement(&w->ctx->running_writers);
    return 0;
}

static unsigned __stdcall a_reader(void *arg)
{
    mt_worker *w = (mt_worker *)arg;
    rig *r = w->ctx->r;
    tf_rng rng;
    uint8_t *buf = (uint8_t *)malloc(5u * BLK);
    static const uint32_t counts[] = { 1, 2, 3, 5 };

    tf_rng_seed(&rng, w->seed);
    if (buf == NULL) {
        TH_FAIL("reader: out of memory");
        return 0;
    }
    while (w->ctx->stop == 0) {
        uint32_t b0 = (uint32_t)tf_rng_below(&rng, NB_A);
        uint32_t c = counts[tf_rng_below(&rng, 4)];
        uint32_t j;
        uint32_t k;
        dmsfz_status st;

        if (b0 + c > NB_A) {
            c = NB_A - b0;
        }
        st = dmsfz_engine_read(r->engine, (uint64_t)b0 * BLK, buf, (size_t)c * BLK);
        if (st != DMSFZ_STATUS_OK) {
            TH_FAIL("reader: read failed: %s", dmsfz_status_string(st));
            break;
        }
        for (j = 0; j < c; j++) {
            for (k = 0; k < BLK / SEC; k++) {
                const uint8_t *sec = buf + (size_t)j * BLK + (size_t)k * SEC;
                uint64_t off = (uint64_t)(b0 + j) * BLK + (uint64_t)k * SEC;
                uint64_t *seen = &w->seen[(size_t)(b0 + j) * (BLK / SEC) + k];
                uint32_t tb;
                uint32_t tw;
                uint64_t ts;

                if (parse_sector(sec, &tb, &tw, &ts)) {
                    if (tb != b0 + j || tw != k) {
                        TH_FAIL("sector at block %u idx %u carries a tag for block %u writer %u", b0 + j, k, tb, tw);
                        goto done;
                    }
                    if (ts < *seen) {
                        TH_FAIL("sector block %u idx %u went backwards: seq %llu after %llu", b0 + j, k,
                                (unsigned long long)ts, (unsigned long long)*seen);
                        goto done;
                    }
                    *seen = ts;
                } else if (memcmp(sec, r->base.mem + off, SEC) == 0) {
                    if (*seen != 0) {
                        TH_FAIL("sector block %u idx %u reverted to the baseline after seq %llu", b0 + j, k,
                                (unsigned long long)*seen);
                        goto done;
                    }
                } else {
                    TH_FAIL("sector block %u idx %u is neither baseline nor a valid tag (torn or lost)", b0 + j, k);
                    goto done;
                }
            }
        }
        w->ops++;
    }
done:
    free(buf);
    return 0;
}

static void run_sector_tags(int overlay, uint32_t stripes, int iters)
{
    enum { WRITERS = 8, READERS = 4 };
    rig r;
    rig_params p;
    mt_ctx ctx;
    mt_worker workers[WRITERS + READERS];
    HANDLE threads[WRITERS + READERS];
    int i;
    uint64_t total_writes = 0;
    uint32_t b;
    dmsfz_engine_stats s;
    dmsfz_overlay_status os;
    uint64_t written_blocks = 0;

    rig_params_default(&p);
    p.volume_size = (uint64_t)NB_A * BLK;
    p.overlay_kind = overlay;
    p.stripes = stripes;
    TF_CHECK(rig_setup(&r, &p));
    TF_OK(rig_open_engine(&r));
    memset(&ctx, 0, sizeof(ctx));
    memset(workers, 0, sizeof(workers));
    memset(threads, 0, sizeof(threads));
    ctx.r = &r;
    ctx.nblocks = NB_A;
    ctx.running_writers = WRITERS;

    for (i = 0; i < WRITERS + READERS; i++) {
        workers[i].ctx = &ctx;
        workers[i].id = i < WRITERS ? i : i - WRITERS;
        workers[i].seed = tf_derive_seed(0x3A00 + (uint64_t)i);
        workers[i].iters = iters;
        if (i < WRITERS) {
            workers[i].last_seq = (uint64_t *)calloc(NB_A, sizeof(uint64_t));
            TF_CHECK(workers[i].last_seq != NULL);
        } else {
            workers[i].seen = (uint64_t *)calloc((size_t)NB_A * (BLK / SEC), sizeof(uint64_t));
            TF_CHECK(workers[i].seen != NULL);
        }
    }
    for (i = 0; i < WRITERS + READERS; i++) {
        threads[i] = tp_thread_start(i < WRITERS ? a_writer : a_reader, &workers[i]);
        TF_CHECK(threads[i] != NULL);
    }
    join_or_die(threads, WRITERS, "sector-tag writers");
    InterlockedExchange(&ctx.stop, 1);
    join_or_die(threads + WRITERS, READERS, "sector-tag readers");
    TF_CHECK_MSG(tf_thread_failures() == 0, "worker threads reported failures");

    /* Final state: every sector holds exactly its owner's last write. */
    for (b = 0; b < NB_A; b++) {
        uint8_t blk[BLK];
        uint32_t k;
        int any = 0;

        TF_OK(dmsfz_engine_read(r.engine, (uint64_t)b * BLK, blk, BLK));
        for (k = 0; k < BLK / SEC; k++) {
            uint64_t last = workers[k].last_seq[b];
            uint8_t expect[SEC];

            if (last == 0) {
                memcpy(expect, r.base.mem + (uint64_t)b * BLK + (uint64_t)k * SEC, SEC);
            } else {
                make_sector(expect, b, k, last);
                any = 1;
            }
            TF_CHECK_MSG(memcmp(expect, blk + (size_t)k * SEC, SEC) == 0,
                         "final content of block %u sector %u is not its owner's last write (lost update)", b, k);
        }
        TF_CHECK(dmsfz_engine_is_redirected(r.engine, (uint64_t)b * BLK) == any);
        written_blocks += (uint64_t)any;
    }
    for (i = 0; i < WRITERS; i++) {
        total_writes += workers[i].ops;
    }
    dmsfz_engine_get_stats(r.engine, &s);
    dmsfz_engine_get_overlay_status(r.engine, &os);
    TF_EQ_U64(os.used_blocks, written_blocks);
    TF_EQ_U64(s.writes, total_writes);
    TF_EQ_U64(s.rmw_ops, total_writes);          /* every write was a partial block write */
    TF_EQ_U64(s.cow_copies, written_blocks);     /* ... and each block was copied up exactly once */
    TF_EQ_U64(s.blocks_allocated, written_blocks);
    rig_check_base_untouched(&r);

    for (i = 0; i < WRITERS + READERS; i++) {
        free(workers[i].last_seq);
        free(workers[i].seen);
    }
    TF_CHECK(rig_teardown(&r) == 0);
}

static void mt_sector_tags_ram(void)
{
    tf_set_context("ram overlay, 64 stripes");
    run_sector_tags(RIG_OVL_RAM, 64, tf_long_mode ? 30000 : 8000);
    tf_set_context("ram overlay, 4 stripes (heavy lock sharing)");
    run_sector_tags(RIG_OVL_RAM, 4, tf_long_mode ? 20000 : 5000);
    tf_set_context("ram overlay, 1 stripe");
    run_sector_tags(RIG_OVL_RAM, 1, tf_long_mode ? 12000 : 3000);
}

static void mt_sector_tags_file(void)
{
    tf_set_context("file-like overlay");
    run_sector_tags(RIG_OVL_MEMFILE, 64, tf_long_mode ? 20000 : 6000);
    tf_set_context("real file overlay");
    run_sector_tags(RIG_OVL_WINFILE, 16, tf_long_mode ? 6000 : 1500);
}

/* ---- Test B: uniform blocks, discards, pairs ---------------------------- */

static void make_block(uint8_t *out, uint32_t block, uint32_t writer, uint64_t seq)
{
    uint32_t k;
    for (k = 0; k < BLK / SEC; k++) {
        make_sector(out + (size_t)k * SEC, block, (writer << 8) | k, seq);
    }
}

/* 0 = baseline, 1 = one writer's complete block, -1 = anything else (torn). */
static int classify_block(const uint8_t *blk, uint32_t block, const uint8_t *baseline)
{
    uint32_t tb;
    uint32_t tw;
    uint64_t ts;
    uint8_t expect[BLK];

    if (memcmp(blk, baseline, BLK) == 0) {
        return 0;
    }
    if (!parse_sector(blk, &tb, &tw, &ts) || tb != block || (tw & 0xFFu) != 0) {
        return -1;
    }
    make_block(expect, block, tw >> 8, ts);
    return memcmp(expect, blk, BLK) == 0 ? 1 : -1;
}

static unsigned __stdcall b_writer(void *arg)
{
    mt_worker *w = (mt_worker *)arg;
    rig *r = w->ctx->r;
    tf_rng rng;
    uint8_t buf[2u * BLK];
    uint64_t seq = 0;
    int i;

    tf_rng_seed(&rng, w->seed);
    for (i = 0; i < w->iters; i++) {
        uint32_t b = (uint32_t)tf_rng_below(&rng, NB_B);
        uint32_t n = (tf_rng_below(&rng, 4) == 0 && b + 1 < NB_B) ? 2u : 1u; /* some pair writes */
        uint32_t j;
        dmsfz_status st;

        seq++;
        for (j = 0; j < n; j++) {
            make_block(buf + (size_t)j * BLK, b + j, (uint32_t)w->id, seq);
        }
        st = dmsfz_engine_write(r->engine, (uint64_t)b * BLK, buf, (size_t)n * BLK);
        if (st != DMSFZ_STATUS_OK) {
            TH_FAIL("block writer %d: write failed: %s", w->id, dmsfz_status_string(st));
            break;
        }
        w->ops++;
    }
    InterlockedDecrement(&w->ctx->running_writers);
    return 0;
}

static unsigned __stdcall b_discarder(void *arg)
{
    mt_worker *w = (mt_worker *)arg;
    rig *r = w->ctx->r;
    tf_rng rng;

    tf_rng_seed(&rng, w->seed);
    while (w->ctx->stop == 0) {
        uint32_t b = (uint32_t)tf_rng_below(&rng, NB_B);
        uint32_t n = 1u + (uint32_t)tf_rng_below(&rng, 3);
        dmsfz_status st;

        if (b + n > NB_B) {
            n = NB_B - b;
        }
        st = dmsfz_engine_discard(r->engine, (uint64_t)b * BLK, (uint64_t)n * BLK);
        if (st != DMSFZ_STATUS_OK) {
            TH_FAIL("discarder: discard failed: %s", dmsfz_status_string(st));
            break;
        }
        w->ops++;
        if ((w->ops & 63u) == 0) {
            Sleep(0); /* give writers a chance to win some races */
        }
    }
    return 0;
}

static unsigned __stdcall b_reader(void *arg)
{
    mt_worker *w = (mt_worker *)arg;
    rig *r = w->ctx->r;
    tf_rng rng;
    uint8_t *buf = (uint8_t *)malloc(4u * BLK);

    tf_rng_seed(&rng, w->seed);
    if (buf == NULL) {
        TH_FAIL("reader: out of memory");
        return 0;
    }
    while (w->ctx->stop == 0) {
        uint32_t b0 = (uint32_t)tf_rng_below(&rng, NB_B);
        uint32_t c = 1u + (uint32_t)tf_rng_below(&rng, 4);
        uint32_t j;
        dmsfz_status st;

        if (b0 + c > NB_B) {
            c = NB_B - b0;
        }
        st = dmsfz_engine_read(r->engine, (uint64_t)b0 * BLK, buf, (size_t)c * BLK);
        if (st != DMSFZ_STATUS_OK) {
            TH_FAIL("reader: read failed: %s", dmsfz_status_string(st));
            break;
        }
        for (j = 0; j < c; j++) {
            if (classify_block(buf + (size_t)j * BLK, b0 + j, r->base.mem + (uint64_t)(b0 + j) * BLK) < 0) {
                TH_FAIL("reader: block %u is neither baseline nor one writer's complete block (torn read)", b0 + j);
                goto done;
            }
        }
        w->ops++;
    }
done:
    free(buf);
    return 0;
}

static void run_uniform_blocks(int overlay, uint32_t stripes, int iters)
{
    enum { WRITERS = 4, DISCARDERS = 2, READERS = 4 };
    rig r;
    rig_params p;
    mt_ctx ctx;
    mt_worker workers[WRITERS + DISCARDERS + READERS];
    HANDLE threads[WRITERS + DISCARDERS + READERS];
    int i;
    uint32_t b;
    uint64_t redirected = 0;
    dmsfz_overlay_status os;

    rig_params_default(&p);
    p.volume_size = (uint64_t)NB_B * BLK;
    p.overlay_kind = overlay;
    p.stripes = stripes;
    TF_CHECK(rig_setup(&r, &p));
    TF_OK(rig_open_engine(&r));
    memset(&ctx, 0, sizeof(ctx));
    memset(workers, 0, sizeof(workers));
    memset(threads, 0, sizeof(threads));
    ctx.r = &r;
    ctx.nblocks = NB_B;
    ctx.running_writers = WRITERS;

    for (i = 0; i < WRITERS + DISCARDERS + READERS; i++) {
        workers[i].ctx = &ctx;
        workers[i].id = i < WRITERS ? i + 1 : i;
        workers[i].seed = tf_derive_seed(0x3B00 + (uint64_t)i);
        workers[i].iters = iters;
    }
    for (i = 0; i < WRITERS + DISCARDERS + READERS; i++) {
        unsigned (__stdcall *fn)(void *) = i < WRITERS ? b_writer : (i < WRITERS + DISCARDERS ? b_discarder : b_reader);
        threads[i] = tp_thread_start(fn, &workers[i]);
        TF_CHECK(threads[i] != NULL);
    }
    join_or_die(threads, WRITERS, "uniform-block writers");
    InterlockedExchange(&ctx.stop, 1);
    join_or_die(threads + WRITERS, DISCARDERS + READERS, "discarders and readers");
    TF_CHECK_MSG(tf_thread_failures() == 0, "worker threads reported failures");

    /* The map and the data must agree: redirected <=> holds a writer's block. */
    for (b = 0; b < NB_B; b++) {
        uint8_t blk[BLK];
        int cls;
        int mapped = dmsfz_engine_is_redirected(r.engine, (uint64_t)b * BLK);

        TF_OK(dmsfz_engine_read(r.engine, (uint64_t)b * BLK, blk, BLK));
        cls = classify_block(blk, b, r.base.mem + (uint64_t)b * BLK);
        TF_CHECK_MSG(cls >= 0, "block %u is torn at the end of the run", b);
        TF_CHECK_MSG((cls == 1) == (mapped == 1), "block %u: redirected=%d but content class=%d", b, mapped, cls);
        redirected += (uint64_t)mapped;
    }
    dmsfz_engine_get_overlay_status(r.engine, &os);
    TF_EQ_U64(os.used_blocks, redirected); /* slot accounting survived thousands of racing discards */
    rig_check_base_untouched(&r);
    TF_CHECK(rig_teardown(&r) == 0);
}

static void mt_uniform_blocks_with_discards(void)
{
    tf_set_context("ram overlay, 64 stripes");
    run_uniform_blocks(RIG_OVL_RAM, 64, tf_long_mode ? 40000 : 12000);
    tf_set_context("ram overlay, 2 stripes");
    run_uniform_blocks(RIG_OVL_RAM, 2, tf_long_mode ? 25000 : 8000);
    tf_set_context("file-like overlay, 8 stripes");
    run_uniform_blocks(RIG_OVL_MEMFILE, 8, tf_long_mode ? 30000 : 8000);
    tf_set_context("real file overlay, 32 stripes");
    run_uniform_blocks(RIG_OVL_WINFILE, 32, tf_long_mode ? 6000 : 1500);
}

void register_mt_tests(void)
{
    TF_REGISTER(mt_sector_tags_ram);
    TF_REGISTER(mt_sector_tags_file);
    TF_REGISTER(mt_uniform_blocks_with_discards);
}
