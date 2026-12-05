/*
 * Overlay exhaustion: when the overlay is full the engine must refuse writes
 * with OVERLAY_FULL, keep serving reads, keep discards working, report the
 * state in telemetry, fire the threshold events in order, and never write the
 * baseline instead.
 */
#include <stdlib.h>
#include <string.h>

#include "test_model.h"

#define B 4096u
#define S 512u

static void write_block(rig *r, model *m, tf_rng *rng, uint64_t block, dmsfz_status expected)
{
    uint8_t *data = (uint8_t *)malloc(B);
    dmsfz_status st;

    TF_CHECK(data != NULL);
    tf_rng_fill(rng, data, B);
    st = dmsfz_engine_write(r->engine, block * B, data, B);
    if (st != expected) {
        free(data);
        tf_fail(__FILE__, __LINE__, "write of block %llu returned %s, expected %s", (unsigned long long)block,
                dmsfz_status_string(st), dmsfz_status_string(expected));
    }
    if (st == DMSFZ_STATUS_OK) {
        model_write(m, block * B, data, B);
    }
    free(data);
}

static void expect_events(rig *r, const uint32_t (*pairs)[2], size_t n)
{
    size_t i;

    TF_CHECK_MSG((size_t)r->nevents == n, "expected %zu level events, got %ld", n, (long)r->nevents);
    for (i = 0; i < n; i++) {
        TF_CHECK_MSG(r->events[i].old_level == pairs[i][0] && r->events[i].new_level == pairs[i][1],
                     "event %zu is %u->%u, expected %u->%u", i, r->events[i].old_level, r->events[i].new_level,
                     pairs[i][0], pairs[i][1]);
        if (i > 0) {
            TF_CHECK(r->events[i].old_level == r->events[i - 1].new_level); /* an unbroken chain */
        }
    }
}

static void exhaustion_full_cycle(void)
{
    rig r;
    rig_params p;
    model m;
    tf_rng rng;
    uint64_t b;
    dmsfz_overlay_status os;
    dmsfz_engine_stats s0;
    dmsfz_engine_stats s1;
    LONG64 base_reads;
    uint8_t sector[S];
    int overlay_kinds[2] = { RIG_OVL_RAM, RIG_OVL_MEMFILE };
    int ki;

    for (ki = 0; ki < 2; ki++) {
        rig_params_default(&p);
        p.volume_size = 4u << 20;               /* 1024 blocks */
        p.overlay_max = 256u * B;               /* the overlay can hold 256 of them */
        p.warn = 128u * B;
        p.crit = 192u * B;
        p.events = 1;
        p.overlay_kind = overlay_kinds[ki];
        tf_set_context("overlay=%s", ki == 0 ? "ram" : "file-like");
        TF_CHECK(rig_setup(&r, &p));
        TF_OK(rig_open_engine(&r));
        TF_CHECK(model_init(&m, &r));
        tf_rng_seed(&rng, tf_derive_seed(0xE000 + (uint64_t)ki));

        /* Fill the overlay exactly to its limit. */
        for (b = 0; b < 256; b++) {
            write_block(&r, &m, &rng, b * 3, DMSFZ_STATUS_OK); /* scattered: every 3rd block */
        }
        dmsfz_engine_get_overlay_status(r.engine, &os);
        TF_EQ_U64(os.used_blocks, 256);
        TF_EQ_U64(os.available_blocks, 0);
        TF_EQ_U64(os.exhausted, 1);
        TF_EQ_U64(os.level, DMSFZ_LEVEL_EXHAUSTED);
        {
            /* Thresholds fire in order, exactly where configured. */
            static const uint32_t expect[3][2] = { { 0, 1 }, { 1, 2 }, { 2, 3 } };
            expect_events(&r, expect, 3);
            TF_EQ_U64(r.events[0].used_bytes, 128u * B);
            TF_EQ_U64(r.events[1].used_bytes, 192u * B);
            TF_EQ_U64(r.events[2].used_bytes, 256u * B);
            TF_EQ_U64(r.events[0].used_bytes, 128u * B);
        }

        /* From now on every write fails, whatever it touches, and the base is not even read. */
        dmsfz_engine_get_stats(r.engine, &s0);
        base_reads = r.base.reads;
        write_block(&r, &m, &rng, 1, DMSFZ_STATUS_OVERLAY_FULL);      /* a new block */
        write_block(&r, &m, &rng, 3, DMSFZ_STATUS_OVERLAY_FULL);      /* an already redirected block */
        TF_STATUS(DMSFZ_STATUS_OVERLAY_FULL, dmsfz_engine_write(r.engine, 2000 * S + S, sector, S)); /* a partial write */
        TF_STATUS(DMSFZ_STATUS_OVERLAY_FULL, dmsfz_engine_write(r.engine, 1000ull * B, sector, S));
        dmsfz_engine_get_stats(r.engine, &s1);
        TF_EQ_U64(s1.rejected_full - s0.rejected_full, 4);
        TF_EQ_U64(s1.overlay_write_ops, s0.overlay_write_ops);
        TF_EQ_U64(s1.writes, s0.writes);
        TF_EQ_U64(r.base.reads, base_reads);
        rig_check_base_untouched(&r);

        /* Reads keep working and are still correct; so do flush and invalid-request rejection. */
        TF_CHECK(model_verify(&m, &r, 1));
        TF_OK(dmsfz_engine_flush(r.engine));
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_write(r.engine, 1, sector, S));
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_write(r.engine, 4u << 20, sector, S));
        dmsfz_engine_get_overlay_status(r.engine, &os);
        TF_EQ_U64(os.exhausted, 1); /* still exhausted: nothing above freed anything */

        /* Recovery: a discard frees space and writes resume. */
        TF_OK(dmsfz_engine_discard(r.engine, 21ull * B, B)); /* block 21 = 7 * 3 */
        model_discard(&m, 21ull * B, B, 0);
        dmsfz_engine_get_overlay_status(r.engine, &os);
        TF_EQ_U64(os.used_blocks, 255);
        TF_EQ_U64(os.exhausted, 0);
        TF_EQ_U64(os.level, DMSFZ_LEVEL_CRITICAL);
        write_block(&r, &m, &rng, 700, DMSFZ_STATUS_OK);        /* takes the freed slot */
        dmsfz_engine_get_overlay_status(r.engine, &os);
        TF_EQ_U64(os.exhausted, 1);

        /* A request that needs more blocks than are free fails whole (single chunk), without
         * exhausting the overlay, and the single-block write that does fit succeeds. */
        TF_OK(dmsfz_engine_discard(r.engine, 24ull * B, B));
        model_discard(&m, 24ull * B, B, 0);
        {
            uint8_t *two = (uint8_t *)malloc(2u * B);
            TF_CHECK(two != NULL);
            tf_rng_fill(&rng, two, 2u * B);
            TF_STATUS(DMSFZ_STATUS_OVERLAY_FULL, dmsfz_engine_write(r.engine, 800ull * B, two, 2u * B));
            free(two);
        }
        dmsfz_engine_get_overlay_status(r.engine, &os);
        TF_EQ_U64(os.used_blocks, 255);
        TF_EQ_U64(os.exhausted, 0);
        TF_EQ_U64(os.level, DMSFZ_LEVEL_CRITICAL);
        TF_CHECK(model_verify(&m, &r, 1)); /* the failed write changed nothing */
        write_block(&r, &m, &rng, 800, DMSFZ_STATUS_OK);
        dmsfz_engine_get_overlay_status(r.engine, &os);
        TF_EQ_U64(os.exhausted, 1);

        /* Dropping everything walks the level back down one step at a time. */
        TF_OK(dmsfz_engine_discard(r.engine, 0, 4u << 20));
        model_discard(&m, 0, 4u << 20, 0);
        dmsfz_engine_get_overlay_status(r.engine, &os);
        TF_EQ_U64(os.used_blocks, 0);
        TF_EQ_U64(os.level, DMSFZ_LEVEL_NORMAL);
        {
            static const uint32_t expect[10][2] = { { 0, 1 }, { 1, 2 }, { 2, 3 }, { 3, 2 }, { 2, 3 },
                                                    { 3, 2 }, { 2, 3 }, { 3, 2 }, { 2, 1 }, { 1, 0 } };
            expect_events(&r, expect, 10);
        }
        TF_CHECK(model_verify(&m, &r, 1));
        rig_check_base_untouched(&r);
        model_free(&m);
        TF_CHECK(rig_teardown(&r) == 0);
    }
}

/* One request that crosses several thresholds at once must still produce one event per level, in order. */
static void exhaustion_events_step_through_levels(void)
{
    static const uint32_t stripes_list[3] = { 64, 8, 1 };
    int si;

    for (si = 0; si < 3; si++) {
        rig r;
        rig_params p;
        uint8_t *data;
        const uint32_t window = stripes_list[si]; /* blocks per lock window */
        const uint32_t cap = 64;                  /* overlay limit in blocks */
        uint32_t written;

        rig_params_default(&p);
        p.volume_size = 4u << 20;
        p.overlay_max = (uint64_t)cap * B;
        p.warn = 16u * B;
        p.crit = 32u * B;
        p.events = 1;
        p.stripes = stripes_list[si];
        tf_set_context("stripes=%u", stripes_list[si]);
        TF_CHECK(rig_setup(&r, &p));
        TF_OK(rig_open_engine(&r));
        data = (uint8_t *)malloc((size_t)cap * B);
        TF_CHECK(data != NULL);
        memset(data, 0x42, (size_t)cap * B);

        /* Fill the whole overlay with ONE request.  With one lock window per request (64 stripes) every
         * threshold is crossed inside a single chunk; with smaller windows the request is several chunks. */
        TF_OK(dmsfz_engine_write(r.engine, 100ull * B, data, (size_t)cap * B));
        {
            static const uint32_t up[3][2] = { { 0, 1 }, { 1, 2 }, { 2, 3 } };
            expect_events(&r, up, 3);
            TF_EQ_U64(r.events[2].used_bytes, (uint64_t)cap * B);
            if (window == 64) {
                /* all three events describe the same instant: the request had completed */
                TF_EQ_U64(r.events[0].used_bytes, (uint64_t)cap * B);
                TF_EQ_U64(r.events[1].used_bytes, (uint64_t)cap * B);
            }
        }

        /* One discard of everything walks all the way back down, one step per event. */
        TF_OK(dmsfz_engine_discard(r.engine, 100ull * B, (uint64_t)cap * B));
        {
            static const uint32_t all[6][2] = { { 0, 1 }, { 1, 2 }, { 2, 3 }, { 3, 2 }, { 2, 1 }, { 1, 0 } };
            expect_events(&r, all, 6);
        }

        /* A request that stops at WARNING..CRITICAL only produces the steps it actually passed. */
        written = 40;
        TF_OK(dmsfz_engine_write(r.engine, 300ull * B, data, (size_t)written * B));
        {
            static const uint32_t part[8][2] = { { 0, 1 }, { 1, 2 }, { 2, 3 }, { 3, 2 }, { 2, 1 }, { 1, 0 },
                                                 { 0, 1 }, { 1, 2 } };
            expect_events(&r, part, 8);
        }
        free(data);
        rig_check_base_untouched(&r);
        TF_CHECK(rig_teardown(&r) == 0);
    }
}

static void exhaustion_overlay_larger_than_volume(void)
{
    rig r;
    rig_params p;
    model m;
    tf_rng rng;
    uint64_t b;
    dmsfz_overlay_status os;

    rig_params_default(&p);
    p.volume_size = 1u << 20;       /* 256 blocks */
    p.overlay_max = 4u << 20;       /* the overlay is four times bigger than the volume */
    p.events = 1;
    tf_set_context("overlay > volume");
    TF_CHECK(rig_setup(&r, &p));
    TF_OK(rig_open_engine(&r));
    TF_CHECK(model_init(&m, &r));
    tf_rng_seed(&rng, tf_derive_seed(0xE100));

    for (b = 0; b < 256; b++) {
        write_block(&r, &m, &rng, b, DMSFZ_STATUS_OK);
    }
    dmsfz_engine_get_overlay_status(r.engine, &os);
    TF_EQ_U64(os.used_blocks, 256);
    TF_EQ_U64(os.max_blocks, 256);      /* clamped to the volume */
    TF_EQ_U64(os.exhausted, 0);         /* every block is redirected; nothing more can ever be needed */
    for (b = 0; b < 256; b++) {
        write_block(&r, &m, &rng, b, DMSFZ_STATUS_OK); /* rewrite everything */
    }
    TF_OK(dmsfz_engine_write(r.engine, 512, m.shadow + 512, S));
    TF_EQ_U64(r.nevents, 0);
    TF_CHECK(model_verify(&m, &r, 1));
    model_free(&m);
    TF_CHECK(rig_teardown(&r) == 0);
}

static void exhaustion_default_thresholds(void)
{
    rig r;
    rig_params p;
    dmsfz_overlay_status os;
    uint8_t blk[B];
    uint64_t b;
    uint64_t warn_at = 0;
    uint64_t crit_at = 0;
    uint64_t full_at = 0;

    rig_params_default(&p);
    p.volume_size = 4u << 20;
    p.overlay_max = 1u << 20; /* thresholds left at 0: defaults of 75% and 90% */
    p.events = 1;
    tf_set_context("default thresholds");
    TF_CHECK(rig_setup(&r, &p));
    TF_OK(rig_open_engine(&r));
    dmsfz_engine_get_overlay_status(r.engine, &os);
    TF_EQ_U64(os.warning_bytes, 786432);      /* 1 MiB - 1 MiB/4 */
    TF_EQ_U64(os.critical_bytes, 943719);     /* 1 MiB - 1 MiB/10 */
    TF_EQ_U64(os.max_bytes, 1u << 20);

    memset(blk, 0x11, sizeof(blk));
    for (b = 0; b < 300; b++) {
        dmsfz_status st = dmsfz_engine_write(r.engine, b * B, blk, B);
        if (st != DMSFZ_STATUS_OK) {
            TF_STATUS(DMSFZ_STATUS_OVERLAY_FULL, st);
            break;
        }
        dmsfz_engine_get_overlay_status(r.engine, &os);
        if (warn_at == 0 && os.level >= DMSFZ_LEVEL_WARNING) warn_at = os.used_blocks;
        if (crit_at == 0 && os.level >= DMSFZ_LEVEL_CRITICAL) crit_at = os.used_blocks;
        if (full_at == 0 && os.level >= DMSFZ_LEVEL_EXHAUSTED) full_at = os.used_blocks;
    }
    TF_EQ_U64(warn_at, 192);   /* 192 * 4096 = 786432 */
    TF_EQ_U64(crit_at, 231);   /* 230 * 4096 = 942080 < 943719 <= 946176 */
    TF_EQ_U64(full_at, 256);
    TF_EQ_U64(r.nevents, 3);
    rig_check_base_untouched(&r);
    TF_CHECK(rig_teardown(&r) == 0);
}

/* The backing store (not the configured limit) runs out first. */
static void exhaustion_backend_out_of_space(void)
{
    rig r;
    rig_params p;
    model m;
    tf_rng rng;
    dmsfz_overlay_status os;
    LONG64 writes_before;
    uint64_t b;
    uint64_t data_offset = 4096;

    rig_params_default(&p);
    p.volume_size = 4u << 20;
    p.overlay_max = 1024u * B;           /* configured: the whole volume */
    p.overlay_kind = RIG_OVL_MEMFILE;
    p.events = 1;
    tf_set_context("physical out-of-space");
    TF_CHECK(rig_setup(&r, &p));
    r.memfile.max_size = data_offset + 100u * B; /* ... but the medium can only hold 100 slots */
    TF_OK(rig_open_engine(&r));
    TF_CHECK(model_init(&m, &r));
    tf_rng_seed(&rng, tf_derive_seed(0xE300));

    for (b = 0; b < 100; b++) {
        write_block(&r, &m, &rng, 10 + b, DMSFZ_STATUS_OK);
    }
    /* The 101st new block hits the physical limit: the engine learns its real capacity. */
    write_block(&r, &m, &rng, 500, DMSFZ_STATUS_OVERLAY_FULL);
    dmsfz_engine_get_overlay_status(r.engine, &os);
    TF_EQ_U64(os.limit_blocks, 100);
    TF_EQ_U64(os.max_blocks, 1024);
    TF_EQ_U64(os.used_blocks, 100);
    TF_EQ_U64(os.exhausted, 1);
    TF_EQ_U64(os.level, DMSFZ_LEVEL_EXHAUSTED);

    /* Exhausted: rejected up front, the medium is not touched again. */
    writes_before = r.memfile.writes;
    write_block(&r, &m, &rng, 10, DMSFZ_STATUS_OVERLAY_FULL);
    write_block(&r, &m, &rng, 501, DMSFZ_STATUS_OVERLAY_FULL);
    TF_EQ_U64(r.memfile.writes, writes_before);
    TF_CHECK(model_verify(&m, &r, 1));
    rig_check_base_untouched(&r);

    /* Discards still work and free slots below the horizon for reuse ... */
    TF_OK(dmsfz_engine_discard(r.engine, 20ull * B, 10ull * B));
    model_discard(&m, 20ull * B, 10ull * B, 0);
    for (b = 0; b < 10; b++) {
        write_block(&r, &m, &rng, 600 + b, DMSFZ_STATUS_OK);
    }
    /* ... but never beyond it: the file is not grown past what it could hold. */
    write_block(&r, &m, &rng, 700, DMSFZ_STATUS_OVERLAY_FULL);
    TF_CHECK(r.memfile.size <= data_offset + 100u * B);
    TF_CHECK(model_verify(&m, &r, 1));
    rig_check_base_untouched(&r);
    model_free(&m);
    TF_CHECK(rig_teardown(&r) == 0);
}

/* A request spanning several lock windows can fail part way: earlier windows stay
 * applied, the failing one changes nothing, later ones are never attempted. */
static void exhaustion_partial_request(void)
{
    rig r;
    rig_params p;
    model m;
    tf_rng rng;
    uint8_t *data;
    const size_t nb = 150;
    int ki;
    int overlay_kinds[2] = { RIG_OVL_RAM, RIG_OVL_MEMFILE };

    for (ki = 0; ki < 2; ki++) {
        dmsfz_overlay_status os;

        rig_params_default(&p);
        p.volume_size = 4u << 20;
        p.overlay_max = 100u * B;
        p.overlay_kind = overlay_kinds[ki];
        tf_set_context("overlay=%s, 150-block request into a 100-block overlay", ki == 0 ? "ram" : "file-like");
        TF_CHECK(rig_setup(&r, &p));
        TF_OK(rig_open_engine(&r));
        TF_CHECK(model_init(&m, &r));
        tf_rng_seed(&rng, tf_derive_seed(0xE400 + (uint64_t)ki));

        data = (uint8_t *)malloc(nb * B);
        TF_CHECK(data != NULL);
        tf_rng_fill(&rng, data, nb * B);
        /* Window 1 (64 blocks) fits; window 2 needs 64 but only 36 remain: all-or-nothing. */
        TF_STATUS(DMSFZ_STATUS_OVERLAY_FULL, dmsfz_engine_write(r.engine, 10ull * B, data, nb * B));
        model_write(&m, 10ull * B, data, 64u * B);
        dmsfz_engine_get_overlay_status(r.engine, &os);
        TF_EQ_U64(os.used_blocks, 64);
        TF_EQ_U64(os.exhausted, 0);
        TF_CHECK(model_verify(&m, &r, 1));

        /* The 36 remaining blocks can still be used by a request that fits. */
        TF_OK(dmsfz_engine_write(r.engine, 300ull * B, data, 36u * B));
        model_write(&m, 300ull * B, data, 36u * B);
        dmsfz_engine_get_overlay_status(r.engine, &os);
        TF_EQ_U64(os.used_blocks, 100);
        TF_EQ_U64(os.exhausted, 1);
        TF_CHECK(model_verify(&m, &r, 1));
        rig_check_base_untouched(&r);
        free(data);
        model_free(&m);
        TF_CHECK(rig_teardown(&r) == 0);
    }
}

/* Many writers race the overlay to exhaustion. */
typedef struct fill_worker {
    rig *r;
    int id;
    uint64_t seed;
    uint64_t *last_seq;   /* per block owned by this worker */
    uint64_t ok_writes;
    uint64_t full_errors;
    volatile LONG *go;
} fill_worker;

#define FILL_WORKERS 8
#define FILL_BLOCKS 1024u

static unsigned __stdcall fill_thread(void *arg)
{
    fill_worker *w = (fill_worker *)arg;
    tf_rng rng;
    uint8_t blk[B];
    uint32_t i;

    tf_rng_seed(&rng, w->seed);
    while (*w->go == 0) {
        Sleep(0);
    }
    for (i = 0; i < 4000; i++) {
        uint32_t b = (uint32_t)tf_rng_below(&rng, FILL_BLOCKS / FILL_WORKERS) * FILL_WORKERS + (uint32_t)w->id;
        uint64_t seq = w->last_seq[b] + 1;
        dmsfz_status st;

        memset(blk, 0, sizeof(blk));
        memcpy(blk, &b, sizeof(b));
        memcpy(blk + 8, &seq, sizeof(seq));
        memset(blk + 16, (int)(seq & 0xFF) ^ w->id, sizeof(blk) - 16);
        st = dmsfz_engine_write(w->r->engine, (uint64_t)b * B, blk, B);
        if (st == DMSFZ_STATUS_OK) {
            w->last_seq[b] = seq;
            w->ok_writes++;
        } else if (st == DMSFZ_STATUS_OVERLAY_FULL) {
            w->full_errors++;
            if (w->full_errors > 50) {
                break;
            }
        } else {
            tf_thread_fail(__FILE__, __LINE__, "unexpected status %s", dmsfz_status_string(st));
            break;
        }
    }
    return 0;
}

static void exhaustion_concurrent_fill(void)
{
    rig r;
    rig_params p;
    fill_worker w[FILL_WORKERS];
    HANDLE th[FILL_WORKERS];
    volatile LONG go = 0;
    int i;
    uint32_t b;
    dmsfz_overlay_status os;
    uint64_t total_ok = 0;
    int round;

    for (round = 0; round < 3; round++) {
        static const uint32_t stripes[3] = { 64, 4, 1 };
        static const uint32_t expect[3][2] = { { 0, 1 }, { 1, 2 }, { 2, 3 } };

        rig_params_default(&p);
        p.volume_size = (uint64_t)FILL_BLOCKS * B;
        p.overlay_max = 300u * B;
        p.warn = 150u * B;
        p.crit = 225u * B;
        p.events = 1;
        p.stripes = stripes[round];
        tf_set_context("8 writers racing to exhaustion, stripes=%u", stripes[round]);
        TF_CHECK(rig_setup(&r, &p));
        TF_OK(rig_open_engine(&r));
        memset(w, 0, sizeof(w));
        memset(th, 0, sizeof(th));
        go = 0;
        for (i = 0; i < FILL_WORKERS; i++) {
            w[i].r = &r;
            w[i].id = i;
            w[i].seed = tf_derive_seed(0xE500 + (uint64_t)round * 16 + (uint64_t)i);
            w[i].last_seq = (uint64_t *)calloc(FILL_BLOCKS, sizeof(uint64_t));
            w[i].go = &go;
            TF_CHECK(w[i].last_seq != NULL);
            th[i] = tp_thread_start(fill_thread, &w[i]);
            TF_CHECK(th[i] != NULL);
        }
        InterlockedExchange(&go, 1);
        TF_CHECK_MSG(WaitForMultipleObjects(FILL_WORKERS, th, TRUE, 120000) != WAIT_TIMEOUT,
                     "fill workers hung (deadlock?)");
        tp_thread_join_all(th, FILL_WORKERS);
        TF_CHECK_MSG(tf_thread_failures() == 0, "worker failures");

        dmsfz_engine_get_overlay_status(r.engine, &os);
        TF_EQ_U64(os.used_blocks, 300);
        TF_EQ_U64(os.exhausted, 1);
        /* Even with 8 threads crossing the thresholds simultaneously, the events came
         * out once each, in order. */
        expect_events(&r, expect, 3);

        /* Every acknowledged write is intact and nothing else was written. */
        for (b = 0; b < FILL_BLOCKS; b++) {
            uint8_t got[B];
            uint64_t seq = w[b % FILL_WORKERS].last_seq[b];
            int mapped = dmsfz_engine_is_redirected(r.engine, (uint64_t)b * B);

            TF_OK(dmsfz_engine_read(r.engine, (uint64_t)b * B, got, B));
            if (seq == 0) {
                uint8_t base[B];
                rig_base_bytes(&r, (uint64_t)b * B, base, B);
                TF_CHECK_MSG(memcmp(got, base, B) == 0 && !mapped, "block %u was never acknowledged but changed", b);
            } else {
                uint32_t gb;
                uint64_t gs;
                memcpy(&gb, got, 4);
                memcpy(&gs, got + 8, 8);
                TF_CHECK_MSG(mapped && gb == b && gs == seq, "block %u lost its last acknowledged write", b);
            }
        }
        for (i = 0; i < FILL_WORKERS; i++) {
            total_ok += w[i].ok_writes;
            free(w[i].last_seq);
        }
        TF_CHECK(total_ok >= 300);
        rig_check_base_untouched(&r);
        TF_CHECK(rig_teardown(&r) == 0);
    }
}

void register_exhaustion_tests(void)
{
    TF_REGISTER(exhaustion_full_cycle);
    TF_REGISTER(exhaustion_events_step_through_levels);
    TF_REGISTER(exhaustion_overlay_larger_than_volume);
    TF_REGISTER(exhaustion_default_thresholds);
    TF_REGISTER(exhaustion_backend_out_of_space);
    TF_REGISTER(exhaustion_partial_request);
    TF_REGISTER(exhaustion_concurrent_fill);
}
