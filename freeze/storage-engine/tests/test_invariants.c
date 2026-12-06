/*
 * Safety invariants:
 *   - the baseline is never written, whatever happens
 *   - a new session never sees (or merges) a previous session's overlay
 *   - stale / foreign / corrupt overlay files are always discarded
 */
#include <stdlib.h>
#include <string.h>

#include "dmsfz_crc32c.h"
#include "test_model.h"

/* The only thing the engine can do to the base is call this: there is no write. */
_Static_assert(sizeof(dmsfz_base_ops) == 2u * sizeof(void *), "dmsfz_base_ops must be {context, read} only");

static void open_session(rig *r, uint64_t generation, const char *boot_id16)
{
    r->p.generation = generation;
    memcpy(r->p.boot_id, boot_id16, 16);
    TF_OK(rig_open_engine(r));
}

/* A reasonably nasty random workload (ignores failures such as OVERLAY_FULL). */
static void hammer(rig *r, model *m, tf_rng *rng, int ops)
{
    int i;

    for (i = 0; i < ops; i++) {
        uint64_t off;
        size_t len;
        uint8_t *data;
        uint32_t kind = (uint32_t)tf_rng_below(rng, 10);

        model_rand_range(rng, m, &off, &len, kind < 7 ? 40 : 400);
        data = (uint8_t *)malloc(len);
        TF_CHECK(data != NULL);
        tf_rng_fill(rng, data, len);
        if (kind < 6) {
            if (dmsfz_engine_write(r->engine, off, data, len) == DMSFZ_STATUS_OK) {
                model_write(m, off, data, len);
            }
        } else if (kind < 8) {
            (void)dmsfz_engine_read(r->engine, off, data, len);
        } else if (kind < 9) {
            if (dmsfz_engine_discard(r->engine, off, len) == DMSFZ_STATUS_OK) {
                model_discard(m, off, len, 0);
            }
        } else {
            (void)dmsfz_engine_flush(r->engine);
        }
        free(data);
    }
}

static void invariant_baseline_untouched(void)
{
    static const struct {
        int base;
        int overlay;
        uint64_t overlay_max_blocks; /* 0 = unlimited */
    } cfgs[] = {
        { TP_BASE_MEM, RIG_OVL_RAM, 0 },     { TP_BASE_MEM, RIG_OVL_MEMFILE, 0 },
        { TP_BASE_FILE, RIG_OVL_WINFILE, 0 }, { TP_BASE_MEM, RIG_OVL_RAM, 64 },
        { TP_BASE_FILE, RIG_OVL_RAM, 100 },   { TP_BASE_MEM, RIG_OVL_WINFILE, 50 },
    };
    size_t ci;

    for (ci = 0; ci < sizeof(cfgs) / sizeof(cfgs[0]); ci++) {
        rig r;
        rig_params p;
        model m;
        tf_rng rng;
        dmsfz_overlay_status st;
        dmsfz_engine_stats s;
        int round;

        rig_params_default(&p);
        p.base_kind = cfgs[ci].base;
        p.overlay_kind = cfgs[ci].overlay;
        p.volume_size = 4u << 20;
        p.overlay_max = cfgs[ci].overlay_max_blocks * 4096u;
        tf_set_context("base=%s overlay=%s limit=%llu blocks", p.base_kind == TP_BASE_MEM ? "mem(readonly pages)" : "file(readonly handle)",
                       p.overlay_kind == RIG_OVL_RAM ? "ram" : (p.overlay_kind == RIG_OVL_MEMFILE ? "file-like" : "winfile"),
                       (unsigned long long)cfgs[ci].overlay_max_blocks);
        TF_CHECK(rig_setup(&r, &p));
        TF_OK(rig_open_engine(&r));
        TF_CHECK(model_init(&m, &r));
        tf_rng_seed(&rng, tf_derive_seed(0x1A00 + ci));

        for (round = 0; round < 6; round++) {
            hammer(&r, &m, &rng, 1500);
            rig_check_base_untouched(&r);
        }
        if (cfgs[ci].overlay_max_blocks != 0) {
            /* Drive the limited overlays all the way to exhaustion. */
            uint64_t b;
            uint8_t sector[512];
            memset(sector, 0xEE, sizeof(sector));
            for (b = 0; b < m.nblocks; b++) {
                dmsfz_status w = dmsfz_engine_write(r.engine, b * 4096u, sector, sizeof(sector));
                if (w == DMSFZ_STATUS_OK) {
                    model_write(&m, b * 4096u, sector, sizeof(sector));
                } else {
                    TF_STATUS(DMSFZ_STATUS_OVERLAY_FULL, w);
                }
            }
            dmsfz_engine_get_overlay_status(r.engine, &st);
            TF_EQ_U64(st.exhausted, 1);
            dmsfz_engine_get_stats(r.engine, &s);
            TF_CHECK(s.rejected_full > 0);
            rig_check_base_untouched(&r);
        }
        TF_CHECK(model_verify(&m, &r, 1));
        rig_check_base_untouched(&r);
        model_free(&m);
        TF_CHECK(rig_teardown(&r) == 0);
    }
}

/* ---- restoration (new session) ------------------------------------------------ */

static void restore_discards_overlay_ram(void)
{
    rig r;
    rig_params p;
    model m;
    tf_rng rng;
    uint8_t *buf;

    rig_params_default(&p);
    p.volume_size = 2u << 20;
    TF_CHECK(rig_setup(&r, &p));
    open_session(&r, 1, "BOOT-ID-0000-001");
    TF_CHECK(model_init(&m, &r));
    tf_rng_seed(&rng, tf_derive_seed(0x1B00));
    hammer(&r, &m, &rng, 2000);
    TF_CHECK(m.mapped_count > 0);
    TF_CHECK(model_verify(&m, &r, 1));

    /* "Reboot": the RAM overlay dies with the engine. */
    rig_close_engine(&r);
    open_session(&r, 2, "BOOT-ID-0000-002");
    buf = (uint8_t *)malloc((size_t)m.vsize);
    TF_CHECK(buf != NULL);
    TF_OK(dmsfz_engine_read(r.engine, 0, buf, (size_t)m.vsize));
    TF_CHECK_MSG(memcmp(buf, m.orig, (size_t)m.vsize) == 0, "new session does not read the baseline");
    TF_EQ_U64(rig_count_redirected(&r), 0);
    free(buf);
    rig_check_base_untouched(&r);
    model_free(&m);
    TF_CHECK(rig_teardown(&r) == 0);
}

static uint64_t medium_size(rig *r)
{
    if (r->p.overlay_kind == RIG_OVL_MEMFILE) {
        return r->memfile.size;
    } else {
        LARGE_INTEGER sz;
        TF_CHECK(GetFileSizeEx(r->winfile.h, &sz));
        return (uint64_t)sz.QuadPart;
    }
}

static void read_medium(rig *r, uint64_t off, void *buf, size_t len)
{
    dmsfz_file_ops ops = r->p.overlay_kind == RIG_OVL_MEMFILE ? tp_memfile_ops(&r->memfile)
                                                              : tp_winfile_ops(&r->winfile);
    TF_OK(ops.read(ops.context, off, buf, len));
}

static void restore_discards_overlay_file_kind(int overlay_kind, uint32_t block)
{
    rig r;
    rig_params p;
    model m1;
    model m2;
    tf_rng rng;
    uint8_t *buf;
    uint8_t header[128];
    dmsfz_overlay_header h;
    uint64_t gen;
    uint64_t data_offset = block > 4096u ? block : 4096u;

    rig_params_default(&p);
    p.overlay_kind = overlay_kind;
    p.block_size = block;
    p.volume_size = 4u << 20;
    TF_CHECK(rig_setup(&r, &p));
    tf_rng_seed(&rng, tf_derive_seed(0x1C00 + block + (uint64_t)overlay_kind));

    /* Session 1 leaves a big, recognisable overlay file behind. */
    open_session(&r, 1, "BOOT-ID-0000-001");
    TF_EQ_U64(r.disk_info.previous_state, DMSFZ_OVL_PREV_FRESH);
    TF_CHECK(model_init(&m1, &r));
    {
        uint64_t b;
        uint8_t *blk = (uint8_t *)malloc(block);
        TF_CHECK(blk != NULL);
        memset(blk, 0xAA, block);
        for (b = 0; b < m1.nblocks; b += 2) {
            TF_OK(dmsfz_engine_write(r.engine, b * block, blk, block));
            model_write(&m1, b * block, blk, block);
        }
        free(blk);
    }
    hammer(&r, &m1, &rng, 800);
    TF_CHECK(model_verify(&m1, &r, 1));
    TF_OK(dmsfz_engine_flush(r.engine));
    TF_CHECK(medium_size(&r) > data_offset + 16u * block); /* session 1 really left data behind */
    rig_close_engine(&r);

    for (gen = 2; gen <= 4; gen++) {
        /* Session N: must not see any of it. */
        char boot[17];
        snprintf(boot, sizeof(boot), "BOOT-ID-0000-%03u", (unsigned)gen);
        open_session(&r, gen, boot);
        TF_EQ_U64(r.disk_info.previous_state, DMSFZ_OVL_PREV_STALE_SESSION);
        TF_EQ_U64(r.disk_info.previous_generation, gen - 1u);
        TF_EQ_U64(r.disk_info.truncated, 1);
        TF_EQ_U64(medium_size(&r), data_offset); /* the old data area was released */

        read_medium(&r, 0, header, sizeof(header));
        TF_OK(dmsfz_overlay_header_decode(header, &h));
        TF_EQ_U64(h.session_generation, gen);
        TF_EQ_U64(h.block_size, block);
        TF_EQ_U64(h.data_offset, data_offset);
        TF_CHECK(memcmp(h.boot_id, boot, 16) == 0);
        TF_EQ_U64(h.volume_size_bytes, p.volume_size);

        buf = (uint8_t *)malloc((size_t)r.p.volume_size);
        TF_CHECK(buf != NULL);
        TF_OK(dmsfz_engine_read(r.engine, 0, buf, (size_t)r.p.volume_size));
        {
            TF_CHECK(model_init(&m2, &r));
            TF_CHECK_MSG(memcmp(buf, m2.orig, (size_t)r.p.volume_size) == 0,
                         "session %llu does not read the baseline", (unsigned long long)gen);
        }
        free(buf);
        TF_EQ_U64(rig_count_redirected(&r), 0);

        /* Partial-block writes must merge with the BASELINE, never with stale file bytes. */
        {
            uint32_t i;
            for (i = 0; i < 20; i++) {
                uint64_t off = ((uint64_t)tf_rng_below(&rng, m2.nblocks - 1)) * block + 512u * (uint32_t)tf_rng_below(&rng, block / 512u);
                uint8_t sec[512];
                tf_rng_fill(&rng, sec, sizeof(sec));
                TF_OK(dmsfz_engine_write(r.engine, off, sec, sizeof(sec)));
                model_write(&m2, off, sec, sizeof(sec));
            }
        }
        TF_CHECK(model_verify(&m2, &r, 1));
        model_free(&m2);
        rig_close_engine(&r);
    }
    rig_check_base_untouched(&r);
    model_free(&m1);
    TF_CHECK(rig_teardown(&r) == 0);
}

static void restore_discards_overlay_file(void)
{
    tf_set_context("file-like medium, 4 KiB blocks");
    restore_discards_overlay_file_kind(RIG_OVL_MEMFILE, 4096);
    tf_set_context("file-like medium, 64 KiB blocks");
    restore_discards_overlay_file_kind(RIG_OVL_MEMFILE, 65536);
    tf_set_context("real file, 4 KiB blocks");
    restore_discards_overlay_file_kind(RIG_OVL_WINFILE, 4096);
}

/* ---- header classification ----------------------------------------------------- */

typedef struct hdr_case {
    const char *name;
    uint32_t expected;
    uint64_t prev_generation;     /* expected previous_generation (0 = not checked) */
} hdr_case;

static dmsfz_overlay_header base_header(const rig *r)
{
    dmsfz_overlay_header h;
    memset(&h, 0, sizeof(h));
    h.version = DMSFZ_OVERLAY_VERSION;
    h.header_size = DMSFZ_OVERLAY_HEADER_SIZE;
    memcpy(h.volume_id, r->p.volume_id, 16);
    h.volume_size_bytes = r->p.volume_size;
    h.sector_size = r->p.sector_size;
    h.block_size = r->p.block_size;
    h.session_generation = r->p.generation;
    memcpy(h.boot_id, r->p.boot_id, 16);
    h.capacity_bytes = r->p.volume_size;
    h.data_offset = 4096;
    return h;
}

/* Puts `bytes` (len) at the start of an overlay medium that otherwise holds stale data. */
static void seed_medium(rig *r, const uint8_t *bytes, size_t len, size_t total_size)
{
    uint8_t *img = (uint8_t *)malloc(total_size);
    dmsfz_file_ops ops = tp_memfile_ops(&r->memfile);

    TF_CHECK(img != NULL);
    memset(img, 0x77, total_size); /* stale "overlay data" */
    memcpy(img, bytes, len);
    TF_OK(ops.set_size(ops.context, 0));
    TF_OK(ops.write(ops.context, 0, img, total_size));
    free(img);
}

static void check_fresh_session(rig *r, uint32_t expected_state, const char *what)
{
    model m;
    uint8_t header[128];
    dmsfz_overlay_header h;

    TF_CHECK_MSG(r->disk_info.previous_state == expected_state, "%s: previous_state=%u expected %u", what,
                 r->disk_info.previous_state, expected_state);
    TF_CHECK(model_init(&m, r));
    TF_CHECK_MSG(rig_compare(r, m.orig, 0, (size_t)m.vsize), "%s: engine does not read the baseline", what);
    TF_EQ_U64(rig_count_redirected(r), 0);
    /* The header now identifies THIS session. */
    {
        dmsfz_file_ops ops = tp_memfile_ops(&r->memfile);
        TF_OK(ops.read(ops.context, 0, header, sizeof(header)));
    }
    TF_OK(dmsfz_overlay_header_decode(header, &h));
    TF_EQ_U64(h.session_generation, r->p.generation);
    TF_CHECK(memcmp(h.boot_id, r->p.boot_id, 16) == 0);
    TF_CHECK(memcmp(h.volume_id, r->p.volume_id, 16) == 0);
    model_free(&m);
}

static void overlay_header_classification(void)
{
    rig r;
    rig_params p;
    uint8_t img[128];
    dmsfz_overlay_header h;
    uint8_t garbage[4096];
    tf_rng rng;
    uint32_t i;

    rig_params_default(&p);
    p.overlay_kind = RIG_OVL_MEMFILE;
    p.volume_size = 1u << 20;
    p.generation = 5;
    tf_rng_seed(&rng, tf_derive_seed(0x1D00));

#define OPEN_CASE(label, expected_state) \
    do { \
        tf_set_context("%s", label); \
        TF_OK(rig_open_engine(&r)); \
        check_fresh_session(&r, expected_state, label); \
        rig_close_engine(&r); \
    } while (0)

    TF_CHECK(rig_setup(&r, &p));

    /* never used */
    OPEN_CASE("empty file", DMSFZ_OVL_PREV_FRESH);

    /* blank header area but a big file */
    {
        uint8_t zeros[1];
        zeros[0] = 0;
        seed_medium(&r, zeros, 0, 3 * 4096);
        memset(r.memfile.data, 0, r.memfile.size);
        OPEN_CASE("all-zero file", DMSFZ_OVL_PREV_FRESH);
    }

    /* garbage */
    tf_rng_fill(&rng, garbage, sizeof(garbage));
    seed_medium(&r, garbage, sizeof(garbage), 5 * 4096);
    OPEN_CASE("random garbage", DMSFZ_OVL_PREV_BAD_MAGIC);

    /* previous session */
    h = base_header(&r);
    h.session_generation = 3;
    memcpy(h.boot_id, "BOOT-ID-OLD-0003", 16);
    dmsfz_overlay_header_encode(&h, img);
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    tf_set_context("stale generation");
    TF_OK(rig_open_engine(&r));
    TF_EQ_U64(r.disk_info.previous_generation, 3);
    TF_EQ_U64(r.disk_info.truncated, 1);
    check_fresh_session(&r, DMSFZ_OVL_PREV_STALE_SESSION, "stale generation");
    rig_close_engine(&r);

    /* same generation and boot id: should be impossible, still discarded */
    h = base_header(&r);
    dmsfz_overlay_header_encode(&h, img);
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    OPEN_CASE("same session", DMSFZ_OVL_PREV_SAME_SESSION);

    /* same generation number, different boot */
    h = base_header(&r);
    memcpy(h.boot_id, "BOOT-ID-OTHER-01", 16);
    dmsfz_overlay_header_encode(&h, img);
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    OPEN_CASE("same generation, other boot", DMSFZ_OVL_PREV_STALE_SESSION);

    /* newer generation than ours (counter rolled back?) */
    h = base_header(&r);
    h.session_generation = 9;
    dmsfz_overlay_header_encode(&h, img);
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    tf_set_context("future generation");
    TF_OK(rig_open_engine(&r));
    TF_EQ_U64(r.disk_info.previous_generation, 9);
    check_fresh_session(&r, DMSFZ_OVL_PREV_FUTURE_SESSION, "future generation");
    rig_close_engine(&r);

    /* another volume / geometry */
    h = base_header(&r);
    h.volume_id[3] ^= 0xFF;
    dmsfz_overlay_header_encode(&h, img);
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    OPEN_CASE("other volume id", DMSFZ_OVL_PREV_OTHER_VOLUME);

    h = base_header(&r);
    h.block_size = 65536;
    dmsfz_overlay_header_encode(&h, img);
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    OPEN_CASE("other block size", DMSFZ_OVL_PREV_OTHER_VOLUME);

    h = base_header(&r);
    h.volume_size_bytes += 512;
    dmsfz_overlay_header_encode(&h, img);
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    OPEN_CASE("other volume size", DMSFZ_OVL_PREV_OTHER_VOLUME);

    h = base_header(&r);
    h.sector_size = 4096;
    dmsfz_overlay_header_encode(&h, img);
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    OPEN_CASE("other sector size", DMSFZ_OVL_PREV_OTHER_VOLUME);

    /* unknown version with a valid CRC */
    h = base_header(&r);
    dmsfz_overlay_header_encode(&h, img);
    img[8] = 2;
    {
        uint32_t crc = dmsfz_crc32c(img, 124);
        img[124] = (uint8_t)crc;
        img[125] = (uint8_t)(crc >> 8);
        img[126] = (uint8_t)(crc >> 16);
        img[127] = (uint8_t)(crc >> 24);
    }
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    OPEN_CASE("unknown format version", DMSFZ_OVL_PREV_BAD_VERSION);

    /* torn / corrupt header */
    h = base_header(&r);
    h.session_generation = 2;
    dmsfz_overlay_header_encode(&h, img);
    img[20] ^= 0x01;
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    OPEN_CASE("bit flip in volume id", DMSFZ_OVL_PREV_BAD_CRC);

    /* short files */
    seed_medium(&r, (const uint8_t *)"DMSFZOVLxxxx", 12, 12);
    OPEN_CASE("12-byte file starting with the magic", DMSFZ_OVL_PREV_BAD_MAGIC);
    {
        uint8_t zeros[50];
        memset(zeros, 0, sizeof(zeros));
        seed_medium(&r, zeros, sizeof(zeros), 50);
        OPEN_CASE("50 zero bytes", DMSFZ_OVL_PREV_FRESH);
    }

    /* I/O trouble while looking at the old header: still discarded. */
    h = base_header(&r);
    h.session_generation = 2;
    dmsfz_overlay_header_encode(&h, img);
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    r.memfile.fail_all_reads = 1;
    tf_set_context("old header unreadable");
    TF_OK(rig_open_engine(&r));
    r.memfile.fail_all_reads = 0;
    TF_EQ_U64(r.disk_info.previous_state, DMSFZ_OVL_PREV_READ_ERROR);
    check_fresh_session(&r, DMSFZ_OVL_PREV_READ_ERROR, "old header unreadable");
    rig_close_engine(&r);

    seed_medium(&r, img, sizeof(img), 40 * 4096);
    r.memfile.fail_get_size = 1;
    tf_set_context("size unavailable");
    TF_OK(rig_open_engine(&r));
    r.memfile.fail_get_size = 0;
    check_fresh_session(&r, DMSFZ_OVL_PREV_READ_ERROR, "size unavailable");
    rig_close_engine(&r);

    /* The release of old data may fail: harmless, the bytes are unreachable. */
    h = base_header(&r);
    h.session_generation = 2;
    dmsfz_overlay_header_encode(&h, img);
    seed_medium(&r, img, sizeof(img), 40 * 4096);
    r.memfile.fail_set_size = 1;
    tf_set_context("truncate fails");
    TF_OK(rig_open_engine(&r));
    r.memfile.fail_set_size = 0;
    TF_EQ_U64(r.disk_info.truncated, 0);
    check_fresh_session(&r, DMSFZ_OVL_PREV_STALE_SESSION, "truncate fails");
    /* Partial-block write on top of stale bytes still merges with the baseline. */
    {
        uint8_t sec[512];
        model m;
        memset(sec, 0x42, sizeof(sec));
        TF_OK(dmsfz_engine_write(r.engine, 7 * 4096u + 1024u, sec, sizeof(sec)));
        TF_CHECK(model_init(&m, &r));
        model_write(&m, 7 * 4096u + 1024u, sec, sizeof(sec));
        TF_CHECK(model_verify(&m, &r, 1));
        model_free(&m);
    }
    rig_close_engine(&r);
#undef OPEN_CASE

    (void)i;
    rig_check_base_untouched(&r);
    TF_CHECK(rig_teardown(&r) == 0);
}

static void overlay_header_every_byte_corruption(void)
{
    rig r;
    rig_params p;
    uint8_t img[128];
    dmsfz_overlay_header h;
    uint32_t off;
    uint32_t variant;

    rig_params_default(&p);
    p.overlay_kind = RIG_OVL_MEMFILE;
    p.volume_size = 1u << 20;
    p.generation = 5;
    TF_CHECK(rig_setup(&r, &p));
    h = base_header(&r);
    h.session_generation = 4;
    dmsfz_overlay_header_encode(&h, img);

    for (variant = 0; variant < 2; variant++) {
        for (off = 0; off < 128; off++) {
            uint8_t bad[128];
            uint32_t expected;

            memcpy(bad, img, sizeof(bad));
            bad[off] ^= variant == 0 ? (uint8_t)(1u << (off % 8)) : 0xFFu;
            seed_medium(&r, bad, sizeof(bad), 6 * 4096);
            tf_set_context("corrupt header byte %u (variant %u)", off, variant);
            TF_OK(rig_open_engine(&r));
            expected = off < 8 ? DMSFZ_OVL_PREV_BAD_MAGIC : DMSFZ_OVL_PREV_BAD_CRC;
            check_fresh_session(&r, expected, "corrupt header");
            rig_close_engine(&r);
        }
    }

    /* Bytes after the 128-byte header are not covered by the CRC: the header stays valid. */
    for (off = 128; off < 4096; off += 97) {
        uint8_t *region = (uint8_t *)malloc(6 * 4096);
        TF_CHECK(region != NULL);
        memset(region, 0, 6 * 4096);
        memcpy(region, img, sizeof(img));
        region[off] = 0xFF;
        seed_medium(&r, region, 6 * 4096, 6 * 4096);
        free(region);
        tf_set_context("padding byte %u set", off);
        TF_OK(rig_open_engine(&r));
        check_fresh_session(&r, DMSFZ_OVL_PREV_STALE_SESSION, "padding noise");
        rig_close_engine(&r);
    }

    rig_check_base_untouched(&r);
    TF_CHECK(rig_teardown(&r) == 0);
}

void register_invariant_tests(void)
{
    TF_REGISTER(invariant_baseline_untouched);
    TF_REGISTER(restore_discards_overlay_ram);
    TF_REGISTER(restore_discards_overlay_file);
    TF_REGISTER(overlay_header_classification);
    TF_REGISTER(overlay_header_every_byte_corruption);
}
