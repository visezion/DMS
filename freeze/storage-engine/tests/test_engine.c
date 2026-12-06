/*
 * Deterministic functional tests of the engine, run over the matrix
 * sector {512, 4096} x block {4 KiB, 64 KiB} x overlay {RAM, file-like medium}.
 */
#include <stdlib.h>
#include <string.h>

#include "test_model.h"

typedef struct ecase {
    uint32_t sector;
    uint32_t block;
    int overlay;
} ecase;

static const ecase k_cases[] = {
    { 512, 4096, RIG_OVL_RAM },     { 512, 4096, RIG_OVL_MEMFILE },
    { 512, 65536, RIG_OVL_RAM },    { 512, 65536, RIG_OVL_MEMFILE },
    { 4096, 4096, RIG_OVL_RAM },    { 4096, 4096, RIG_OVL_MEMFILE },
    { 4096, 65536, RIG_OVL_RAM },   { 4096, 65536, RIG_OVL_MEMFILE },
};
#define NCASES (sizeof(k_cases) / sizeof(k_cases[0]))

static const char *overlay_name(int kind)
{
    return kind == RIG_OVL_RAM ? "ram" : (kind == RIG_OVL_MEMFILE ? "file-like" : "winfile");
}

static void case_params(const ecase *c, rig_params *p)
{
    rig_params_default(p);
    p->sector_size = c->sector;
    p->block_size = c->block;
    p->overlay_kind = c->overlay;
    /* 2 MiB plus five sectors: the final block is short whenever block > sector. */
    p->volume_size = (2u << 20) + 5u * c->sector;
}

/* Common fixture. */
typedef struct fixture {
    rig r;
    model m;
    tf_rng rng;
} fixture;

static void fx_open(fixture *f, const rig_params *p, uint64_t seed_salt)
{
    TF_CHECK(rig_setup(&f->r, p));
    TF_OK(rig_open_engine(&f->r));
    TF_CHECK(model_init(&f->m, &f->r));
    tf_rng_seed(&f->rng, tf_derive_seed(seed_salt));
}

static void fx_close(fixture *f)
{
    rig_check_base_untouched(&f->r);
    model_free(&f->m);
    TF_CHECK(rig_teardown(&f->r) == 0);
}

/* Random write that must succeed and is applied to the model. */
static void fx_write(fixture *f, uint64_t off, size_t len)
{
    uint8_t *data = (uint8_t *)malloc(len > 0 ? len : 1u);
    dmsfz_status st;

    TF_CHECK(data != NULL);
    tf_rng_fill(&f->rng, data, len);
    st = dmsfz_engine_write(f->r.engine, off, data, len);
    if (st != DMSFZ_STATUS_OK) {
        free(data);
        tf_fail(__FILE__, __LINE__, "write(off=%llu, len=%zu) failed: %s", (unsigned long long)off, len,
                dmsfz_status_string(st));
    }
    model_write(&f->m, off, data, len);
    free(data);
}

/* Read through the engine and compare with the model's shadow. */
static void fx_check_read(fixture *f, uint64_t off, size_t len)
{
    uint8_t *buf = (uint8_t *)malloc(len > 0 ? len : 1u);
    dmsfz_status st;

    TF_CHECK(buf != NULL);
    st = dmsfz_engine_read(f->r.engine, off, buf, len);
    if (st != DMSFZ_STATUS_OK) {
        free(buf);
        tf_fail(__FILE__, __LINE__, "read(off=%llu, len=%zu) failed: %s", (unsigned long long)off, len,
                dmsfz_status_string(st));
    }
    if (len > 0 && memcmp(buf, f->m.shadow + off, len) != 0) {
        size_t i = 0;
        while (buf[i] == f->m.shadow[off + i]) {
            i++;
        }
        free(buf);
        tf_fail(__FILE__, __LINE__, "read(off=%llu, len=%zu): first mismatch at volume offset %llu",
                (unsigned long long)off, len, (unsigned long long)(off + i));
    }
    free(buf);
}

static dmsfz_engine_stats fx_stats(fixture *f)
{
    dmsfz_engine_stats s;
    dmsfz_engine_get_stats(f->r.engine, &s);
    return s;
}

static dmsfz_overlay_status fx_status(fixture *f)
{
    dmsfz_overlay_status s;
    dmsfz_engine_get_overlay_status(f->r.engine, &s);
    return s;
}

#define FOR_EACH_CASE(i) for ((i) = 0; (i) < NCASES; (i)++)

/* ---- read-through --------------------------------------------------------- */

static void engine_read_through(void)
{
    size_t ci;

    FOR_EACH_CASE(ci) {
        const ecase *c = &k_cases[ci];
        rig_params p;
        fixture f;
        int i;
        dmsfz_engine_stats s;
        uint64_t nsec;

        tf_set_context("sector=%u block=%u overlay=%s", c->sector, c->block, overlay_name(c->overlay));
        case_params(c, &p);
        fx_open(&f, &p, 0xE100 + ci);
        nsec = f.m.vsize / c->sector;

        for (i = 0; i < 200; i++) {
            uint64_t off;
            size_t len;
            model_rand_range(&f.rng, &f.m, &off, &len, 300);
            fx_check_read(&f, off, len);
        }
        fx_check_read(&f, 0, (size_t)f.m.vsize);
        fx_check_read(&f, (nsec - 1) * c->sector, c->sector); /* the very last sector */

        s = fx_stats(&f);
        TF_EQ_U64(s.reads, 202);
        TF_EQ_U64(s.read_blocks_overlay, 0);
        TF_EQ_U64(s.overlay_read_ops, 0); /* nothing is redirected: the overlay is never read */
        TF_CHECK(s.base_read_ops >= 202);
        TF_EQ_U64(fx_status(&f).used_blocks, 0);
        TF_CHECK(model_verify(&f.m, &f.r, 1));
        fx_close(&f);
    }
}

/* ---- write redirect --------------------------------------------------------- */

static void engine_write_redirect(void)
{
    size_t ci;

    FOR_EACH_CASE(ci) {
        const ecase *c = &k_cases[ci];
        rig_params p;
        fixture f;
        uint64_t blocks[4];
        size_t k;
        dmsfz_engine_stats s;
        const uint32_t B = c->block;

        tf_set_context("sector=%u block=%u overlay=%s", c->sector, c->block, overlay_name(c->overlay));
        case_params(c, &p);
        fx_open(&f, &p, 0xE200 + ci);

        blocks[0] = 0;
        blocks[1] = 2;
        blocks[2] = f.m.nblocks / 2;
        blocks[3] = f.m.nblocks - 3;
        for (k = 0; k < 4; k++) {
            uint64_t b = blocks[k];
            fx_write(&f, b * B, B);
            fx_check_read(&f, b * B, B);
            /* neighbours are still baseline */
            fx_check_read(&f, (b > 0 ? b - 1 : 0) * B, B);
            fx_check_read(&f, (b + 1) * B, B);
        }
        TF_CHECK(model_verify(&f.m, &f.r, 1));
        for (k = 0; k < 4; k++) {
            TF_CHECK(dmsfz_engine_is_redirected(f.r.engine, blocks[k] * B) == 1);
        }
        TF_CHECK(dmsfz_engine_is_redirected(f.r.engine, 1ull * B) == 0);

        s = fx_stats(&f);
        TF_EQ_U64(s.writes, 4);
        TF_EQ_U64(s.write_bytes, 4ull * B);
        TF_EQ_U64(s.blocks_allocated, 4);
        TF_EQ_U64(s.blocks_rewritten, 0);
        TF_EQ_U64(s.rmw_ops, 0);
        TF_EQ_U64(s.cow_copies, 0);
        TF_EQ_U64(s.overlay_write_ops, 4);

        /* Rewriting an already redirected block updates it in place. */
        fx_write(&f, blocks[2] * B, B);
        s = fx_stats(&f);
        TF_EQ_U64(s.blocks_rewritten, 1);
        TF_EQ_U64(s.blocks_allocated, 4);
        TF_EQ_U64(fx_status(&f).used_blocks, 4);
        TF_CHECK(model_verify(&f.m, &f.r, 1));
        fx_close(&f);
    }
}

/* ---- partial block read-modify-write -------------------------------------- */

static void engine_partial_block_rmw(void)
{
    size_t ci;

    FOR_EACH_CASE(ci) {
        const ecase *c = &k_cases[ci];
        rig_params p;
        fixture f;
        dmsfz_engine_stats s;
        const uint32_t B = c->block;
        const uint32_t S = c->sector;
        uint64_t last_block_start;

        tf_set_context("sector=%u block=%u overlay=%s", c->sector, c->block, overlay_name(c->overlay));
        case_params(c, &p);
        fx_open(&f, &p, 0xE300 + ci);

        if (B == S) {
            /* A block is a single sector: no write can be partial. */
            fx_write(&f, 5ull * B, S);
            s = fx_stats(&f);
            TF_EQ_U64(s.rmw_ops, 0);
            TF_EQ_U64(s.cow_copies, 0);
            TF_CHECK(model_verify(&f.m, &f.r, 1));
            fx_close(&f);
            continue;
        }

        /* One sector in the middle of an unmapped block: copy-up from the base. */
        fx_write(&f, 5ull * B + S, S);
        fx_check_read(&f, 5ull * B, B);
        s = fx_stats(&f);
        TF_EQ_U64(s.rmw_ops, 1);
        TF_EQ_U64(s.cow_copies, 1);
        TF_EQ_U64(s.blocks_allocated, 1);
        TF_EQ_U64(s.blocks_rewritten, 0);

        /* A second sector in the now redirected block is merged in place. */
        fx_write(&f, 5ull * B + 2ull * S, S);
        fx_check_read(&f, 5ull * B, B);
        s = fx_stats(&f);
        TF_EQ_U64(s.rmw_ops, 2);
        TF_EQ_U64(s.cow_copies, 1);
        TF_EQ_U64(s.blocks_allocated, 1);
        TF_EQ_U64(s.blocks_rewritten, 1);

        /* First sector of a block (no head), last sector of a block (no tail). */
        fx_write(&f, 6ull * B, S);
        fx_write(&f, 7ull * B + (B - S), S);
        fx_check_read(&f, 6ull * B, 2ull * B);

        /* A request that is partial at both ends: [9B + S, 10B + S). */
        fx_write(&f, 9ull * B + S, B);
        fx_check_read(&f, 9ull * B, 2ull * B);
        s = fx_stats(&f);
        TF_EQ_U64(s.cow_copies, 5); /* blocks 5, 6, 7, 9, 10 */

        /* The last sector of the volume (the final block is short). */
        last_block_start = f.m.vsize - (f.m.vsize % B != 0 ? f.m.vsize % B : B);
        fx_write(&f, f.m.vsize - S, S);
        fx_check_read(&f, last_block_start, (size_t)(f.m.vsize - last_block_start));

        TF_CHECK(model_verify(&f.m, &f.r, 1));
        fx_close(&f);
    }
}

/* ---- multi-block spanning I/O ----------------------------------------------- */

static void engine_multi_block_span(void)
{
    static const uint32_t stripes[] = { 1, 2, 64 };
    size_t ci;
    size_t si;

    FOR_EACH_CASE(ci) {
        for (si = 0; si < sizeof(stripes) / sizeof(stripes[0]); si++) {
            const ecase *c = &k_cases[ci];
            rig_params p;
            fixture f;
            uint64_t span_blocks;
            uint64_t start;
            size_t len;
            const uint32_t B = c->block;
            const uint32_t S = c->sector;

            tf_set_context("sector=%u block=%u overlay=%s stripes=%u", c->sector, c->block,
                           overlay_name(c->overlay), stripes[si]);
            case_params(c, &p);
            p.stripes = stripes[si];
            fx_open(&f, &p, 0xE400 + ci * 8 + si);

            /* Long enough to need several lock windows, short enough for the volume. */
            span_blocks = 3ull * stripes[si] + 5ull;
            if (span_blocks > f.m.nblocks - 4) {
                span_blocks = f.m.nblocks - 4;
            }
            if (B > S) {
                start = 1ull * B + S;                     /* partial head */
                len = (size_t)(span_blocks * B - 2ull * S); /* partial tail */
            } else {
                start = 1ull * B;
                len = (size_t)(span_blocks * B);
            }
            fx_write(&f, start, len);
            fx_check_read(&f, 0, (size_t)(start + len + 2ull * B)); /* one big read across everything */
            TF_CHECK(model_verify(&f.m, &f.r, 1));

            /* Overlap it with differently aligned writes: now mostly in-place updates. */
            fx_write(&f, start + 3ull * S, len / 2u - (len / 2u) % S);
            fx_write(&f, 2ull * B, B > S ? S : B);
            fx_write(&f, start + len - 3ull * S, 3ull * S);
            TF_CHECK(model_verify(&f.m, &f.r, 1));

            /* Reads that start and end mid-block. */
            fx_check_read(&f, start + S, len - 2ull * S);
            fx_close(&f);
        }
    }
}

/* ---- misaligned requests -------------------------------------------------- */

static void engine_misaligned_rejected(void)
{
    size_t ci;

    FOR_EACH_CASE(ci) {
        const ecase *c = &k_cases[ci];
        rig_params p;
        fixture f;
        uint8_t *buf;
        dmsfz_engine_stats s0;
        dmsfz_engine_stats s1;
        const uint32_t S = c->sector;
        uint64_t bad_offsets[6];
        size_t nbad = 0;
        size_t i;
        uint64_t rejected = 0;

        tf_set_context("sector=%u block=%u overlay=%s", c->sector, c->block, overlay_name(c->overlay));
        case_params(c, &p);
        fx_open(&f, &p, 0xE500 + ci);
        buf = (uint8_t *)malloc(4u * S);
        TF_CHECK(buf != NULL);
        memset(buf, 0xA5, 4u * S);

        bad_offsets[nbad++] = 1;
        bad_offsets[nbad++] = S - 1u;
        bad_offsets[nbad++] = S + 1u;
        bad_offsets[nbad++] = 2ull * S + 511u;
        if (S == 4096) {
            bad_offsets[nbad++] = 512; /* 512-aligned is NOT enough on a 4 KiB-sector volume */
            bad_offsets[nbad++] = 2048;
        }

        s0 = fx_stats(&f);
        for (i = 0; i < nbad; i++) {
            TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_read(f.r.engine, bad_offsets[i], buf, S));
            TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_write(f.r.engine, bad_offsets[i], buf, S));
            TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_discard(f.r.engine, bad_offsets[i], S));
            rejected += 3;
        }
        /* Misaligned lengths. */
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_read(f.r.engine, 0, buf, S - 1u));
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_write(f.r.engine, 0, buf, S + 1u));
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_discard(f.r.engine, 0, 1));
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_write(f.r.engine, 0, buf, 1));
        rejected += 4;
        /* Misaligned AND beyond the end: alignment is reported first. */
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_write(f.r.engine, f.m.vsize + 1u, buf, S));
        rejected += 1;
        /* NULL buffer with data to transfer. */
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_write(f.r.engine, 0, NULL, S));
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_read(f.r.engine, 0, NULL, S));
        rejected += 2;

        s1 = fx_stats(&f);
        TF_EQ_U64(s1.rejected_invalid - s0.rejected_invalid, rejected);
        TF_EQ_U64(s1.writes, 0);
        TF_EQ_U64(s1.reads, 0);
        TF_EQ_U64(s1.overlay_write_ops, 0);
        TF_EQ_U64(fx_status(&f).used_blocks, 0);
        TF_CHECK(model_verify(&f.m, &f.r, 1));
        free(buf);
        fx_close(&f);
    }
}

/* ---- end-of-volume edges and overflow ---------------------------------------- */

static void engine_eov_edges(void)
{
    size_t ci;

    FOR_EACH_CASE(ci) {
        const ecase *c = &k_cases[ci];
        rig_params p;
        fixture f;
        uint8_t *buf;
        const uint32_t S = c->sector;
        const uint64_t V = (2ull << 20) + 5ull * S;
        uint64_t huge_aligned;

        tf_set_context("sector=%u block=%u overlay=%s", c->sector, c->block, overlay_name(c->overlay));
        case_params(c, &p);
        fx_open(&f, &p, 0xE600 + ci);
        buf = (uint8_t *)malloc(4u * S);
        TF_CHECK(buf != NULL);
        memset(buf, 0x5A, 4u * S);

        /* Exactly the last sector: allowed. */
        fx_write(&f, V - S, S);
        fx_check_read(&f, V - S, S);
        /* Zero length at the end: allowed; one past the end: not. */
        TF_OK(dmsfz_engine_read(f.r.engine, V, buf, 0));
        TF_OK(dmsfz_engine_write(f.r.engine, V, buf, 0));
        TF_OK(dmsfz_engine_discard(f.r.engine, V, 0));
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_read(f.r.engine, V + S, buf, 0));
        /* Straddling or beyond the end. */
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_read(f.r.engine, V - S, buf, 2u * S));
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_write(f.r.engine, V - S, buf, 2u * S));
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_read(f.r.engine, V, buf, S));
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_write(f.r.engine, V, buf, S));
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_discard(f.r.engine, V - S, 2ull * S));
        /* Arithmetic overflow must not wrap into a valid-looking range. */
        huge_aligned = UINT64_MAX - (S - 1u); /* 2^64 - S: a multiple of S */
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_read(f.r.engine, huge_aligned, buf, 2u * S));
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_write(f.r.engine, huge_aligned, buf, 2u * S));
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_discard(f.r.engine, huge_aligned, 2ull * S));
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_discard(f.r.engine, S, UINT64_MAX - (S - 1u)));
        {
            size_t huge_len = (size_t)(SIZE_MAX - (S - 1u)); /* multiple of S */
            TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_read(f.r.engine, S, buf, huge_len));
            TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_write(f.r.engine, S, buf, huge_len));
        }
        /* None of that changed anything. */
        TF_CHECK(model_verify(&f.m, &f.r, 1));
        TF_EQ_U64(fx_status(&f).used_blocks, 1);
        free(buf);
        fx_close(&f);
    }
}

/* ---- discard --------------------------------------------------------------- */

static void engine_discard_semantics(void)
{
    size_t ci;

    FOR_EACH_CASE(ci) {
        const ecase *c = &k_cases[ci];
        rig_params p;
        fixture f;
        const uint32_t B = c->block;
        const uint32_t S = c->sector;
        uint64_t b;
        uint64_t used_before;
        dmsfz_engine_stats s;
        uint64_t dropped_expected;

        tf_set_context("sector=%u block=%u overlay=%s", c->sector, c->block, overlay_name(c->overlay));
        case_params(c, &p);
        fx_open(&f, &p, 0xE700 + ci);

        /* Redirect blocks 3..12 completely, 20 partially, and the (short) last block. */
        fx_write(&f, 3ull * B, 10ull * B);
        fx_write(&f, 20ull * B + (B > S ? S : 0), S);
        fx_write(&f, f.m.vsize - S, S);
        TF_CHECK(model_verify(&f.m, &f.r, 1));

        /* Exactly one block. */
        model_discard(&f.m, 5ull * B, B, 0);
        TF_OK(dmsfz_engine_discard(f.r.engine, 5ull * B, B));
        TF_CHECK(dmsfz_engine_is_redirected(f.r.engine, 5ull * B) == 0);
        TF_CHECK(model_verify(&f.m, &f.r, 1));

        /* A range that covers blocks 7 and 9 only partially: only block 8 goes. */
        if (B > S) {
            model_discard(&f.m, 7ull * B + S, 2ull * B, 0);
            TF_OK(dmsfz_engine_discard(f.r.engine, 7ull * B + S, 2ull * B));
            TF_CHECK(dmsfz_engine_is_redirected(f.r.engine, 7ull * B) == 1);
            TF_CHECK(dmsfz_engine_is_redirected(f.r.engine, 8ull * B) == 0);
            TF_CHECK(dmsfz_engine_is_redirected(f.r.engine, 9ull * B) == 1);
            TF_CHECK(model_verify(&f.m, &f.r, 1));
        }

        /* Sub-block discards drop nothing. */
        used_before = fx_status(&f).used_blocks;
        if (B > S) {
            model_discard(&f.m, 10ull * B, S, 0);
            TF_OK(dmsfz_engine_discard(f.r.engine, 10ull * B, S));
            TF_EQ_U64(fx_status(&f).used_blocks, used_before);
        }

        /* Discarding ranges that were never redirected is fine and changes nothing. */
        TF_OK(dmsfz_engine_discard(f.r.engine, (f.m.nblocks - 8ull) * B, 4ull * B));
        TF_EQ_U64(fx_status(&f).used_blocks, used_before);

        /* Re-writing a discarded block works and re-redirects it. */
        fx_write(&f, 5ull * B, S);
        TF_CHECK(dmsfz_engine_is_redirected(f.r.engine, 5ull * B) == 1);
        TF_CHECK(model_verify(&f.m, &f.r, 1));

        /* A discard that reaches the end of the volume also drops the short last block. */
        model_discard(&f.m, f.m.vsize - 2ull * B, 2ull * B, 0);
        TF_OK(dmsfz_engine_discard(f.r.engine, f.m.vsize - 2ull * B, 2ull * B));
        TF_CHECK(model_verify(&f.m, &f.r, 1));

        /* Everything. */
        dropped_expected = fx_status(&f).used_blocks;
        s = fx_stats(&f);
        model_discard(&f.m, 0, f.m.vsize, 0);
        TF_OK(dmsfz_engine_discard(f.r.engine, 0, f.m.vsize));
        TF_EQ_U64(fx_status(&f).used_blocks, 0);
        TF_EQ_U64(fx_stats(&f).blocks_discarded - s.blocks_discarded, dropped_expected);
        for (b = 0; b < f.m.nblocks; b++) {
            TF_CHECK(dmsfz_engine_is_redirected(f.r.engine, b * B) == 0);
        }
        fx_check_read(&f, 0, (size_t)f.m.vsize); /* all baseline again */
        TF_CHECK(memcmp(f.m.shadow, f.m.orig, (size_t)f.m.vsize) == 0);
        TF_CHECK(model_verify(&f.m, &f.r, 1));

        /* Validation. */
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_discard(f.r.engine, 1, S));
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_discard(f.r.engine, 0, S + 1u));
        TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_discard(f.r.engine, f.m.vsize, S));
        TF_OK(dmsfz_engine_discard(f.r.engine, 0, 0));
        fx_close(&f);
    }
}

static void engine_discard_noop_flag(void)
{
    rig_params p;
    fixture f;
    const uint32_t B = 4096;

    tf_set_context("DMSFZ_ENGINE_FLAG_DISCARD_NOOP");
    rig_params_default(&p);
    p.flags = DMSFZ_ENGINE_FLAG_DISCARD_NOOP;
    fx_open(&f, &p, 0xE7F0);

    fx_write(&f, 3ull * B, 4ull * B);
    TF_OK(dmsfz_engine_discard(f.r.engine, 3ull * B, 4ull * B)); /* acknowledged ... */
    model_discard(&f.m, 3ull * B, 4ull * B, 1);                   /* ... and ignored */
    TF_CHECK(model_verify(&f.m, &f.r, 1));
    TF_EQ_U64(fx_status(&f).used_blocks, 4);
    TF_EQ_U64(fx_stats(&f).blocks_discarded, 0);
    TF_EQ_U64(fx_stats(&f).discards, 1);
    /* Validation still applies. */
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_discard(f.r.engine, 1, 512));
    fx_close(&f);
}

/* ---- flush ------------------------------------------------------------------ */

static void engine_flush(void)
{
    size_t ci;

    FOR_EACH_CASE(ci) {
        const ecase *c = &k_cases[ci];
        rig_params p;
        fixture f;
        LONG64 base_reads;
        LONG64 mf_flushes;
        const uint32_t B = c->block;

        tf_set_context("sector=%u block=%u overlay=%s", c->sector, c->block, overlay_name(c->overlay));
        case_params(c, &p);
        fx_open(&f, &p, 0xE800 + ci);

        fx_write(&f, 4ull * B, B);
        base_reads = f.r.base.reads;
        mf_flushes = f.r.memfile.flushes; /* the disk overlay flushes its header once at creation */
        TF_OK(dmsfz_engine_flush(f.r.engine));
        TF_OK(dmsfz_engine_flush(f.r.engine));
        TF_EQ_U64(fx_stats(&f).flushes, 2);
        if (c->overlay == RIG_OVL_MEMFILE) {
            TF_EQ_U64(f.r.memfile.flushes - mf_flushes, 2); /* reaches the overlay medium ... */
        }
        TF_EQ_U64(f.r.base.reads, base_reads);              /* ... and never the base */
        TF_CHECK(model_verify(&f.m, &f.r, 1));
        fx_close(&f);
    }
}

/* ---- short last block ------------------------------------------------------- */

static void engine_short_last_block(void)
{
    rig_params p;
    fixture f;
    const uint32_t B = 4096;
    const uint32_t S = 512;
    uint64_t tail_start;

    tf_set_context("volume = 3 blocks + 2 sectors");
    rig_params_default(&p);
    p.volume_size = 3ull * B + 2ull * S;
    fx_open(&f, &p, 0xE900);
    tail_start = 3ull * B;

    /* Covering the whole short block needs no base read and no RMW. */
    fx_write(&f, tail_start, 2ull * S);
    TF_EQ_U64(fx_stats(&f).rmw_ops, 0);
    TF_EQ_U64(fx_stats(&f).base_read_ops, 0);
    fx_check_read(&f, tail_start, 2ull * S);
    TF_CHECK(model_verify(&f.m, &f.r, 1));

    /* Discard that reaches the end drops it. */
    model_discard(&f.m, tail_start, 2ull * S, 0);
    TF_OK(dmsfz_engine_discard(f.r.engine, tail_start, 2ull * S));
    TF_CHECK(dmsfz_engine_is_redirected(f.r.engine, tail_start) == 0);
    TF_CHECK(model_verify(&f.m, &f.r, 1));

    /* Only the last sector: partial write of the short block (head from the base). */
    fx_write(&f, tail_start + S, S);
    TF_EQ_U64(fx_stats(&f).rmw_ops, 1);
    TF_EQ_U64(fx_stats(&f).cow_copies, 1);
    fx_check_read(&f, tail_start, 2ull * S);

    /* A write spanning the last full block and the short block. */
    fx_write(&f, 2ull * B + S, B + S); /* ends exactly at the end of the volume */
    TF_CHECK(model_verify(&f.m, &f.r, 1));

    /* A discard that stops one block short of the end leaves the short block alone. */
    {
        uint64_t used = fx_status(&f).used_blocks;
        model_discard(&f.m, 0, 2ull * B, 0);
        TF_OK(dmsfz_engine_discard(f.r.engine, 0, 2ull * B));
        TF_EQ_U64(fx_status(&f).used_blocks, used);
        TF_CHECK(model_verify(&f.m, &f.r, 1));
    }
    fx_close(&f);
}

/* ---- exact counters and request coalescing ---------------------------------- */

static void engine_stats_and_coalescing(void)
{
    rig_params p;
    fixture f;
    dmsfz_engine_stats s;
    dmsfz_overlay_status os;
    const uint32_t B = 4096;
    const uint32_t S = 512;
    uint8_t scratch[512];

    tf_set_context("scripted counter run, B=4096 S=512");
    rig_params_default(&p);
    p.volume_size = 1u << 20;
    fx_open(&f, &p, 0xEA00);

    /* 1. A read of two unmapped blocks is ONE base read. */
    fx_check_read(&f, 0, 2ull * B);
    s = fx_stats(&f);
    TF_EQ_U64(s.reads, 1);
    TF_EQ_U64(s.read_bytes, 2ull * B);
    TF_EQ_U64(s.read_blocks_base, 2);
    TF_EQ_U64(s.read_blocks_overlay, 0);
    TF_EQ_U64(s.base_read_ops, 1);
    TF_EQ_U64(s.overlay_read_ops, 0);

    /* 2. One new block. */
    fx_write(&f, 10ull * B, B);
    s = fx_stats(&f);
    TF_EQ_U64(s.writes, 1);
    TF_EQ_U64(s.write_bytes, B);
    TF_EQ_U64(s.blocks_allocated, 1);
    TF_EQ_U64(s.overlay_write_ops, 1);

    /* 3. Four more consecutive new blocks: consecutive slots, one backend write. */
    fx_write(&f, 11ull * B, 4ull * B);
    s = fx_stats(&f);
    TF_EQ_U64(s.blocks_allocated, 5);
    TF_EQ_U64(s.overlay_write_ops, 2);

    /* 4. Reading those five blocks back is ONE overlay read. */
    fx_check_read(&f, 10ull * B, 5ull * B);
    s = fx_stats(&f);
    TF_EQ_U64(s.read_blocks_overlay, 5);
    TF_EQ_U64(s.overlay_read_ops, 1);
    TF_EQ_U64(s.base_read_ops, 1);

    /* A read that alternates unmapped/mapped/unmapped splits into three transfers. */
    fx_check_read(&f, 9ull * B, 7ull * B); /* base | overlay x5 | base */
    s = fx_stats(&f);
    TF_EQ_U64(s.base_read_ops, 3);
    TF_EQ_U64(s.overlay_read_ops, 2);

    /* 5. Sector 2 of an unmapped block: head and tail both come from the base. */
    fx_write(&f, 20ull * B + 2ull * S, S);
    s = fx_stats(&f);
    TF_EQ_U64(s.rmw_ops, 1);
    TF_EQ_U64(s.cow_copies, 1);
    TF_EQ_U64(s.base_read_ops, 5);
    TF_EQ_U64(s.blocks_allocated, 6);
    TF_EQ_U64(s.overlay_write_ops, 3);

    /* 6. Sector 0 of an unmapped block: only a tail. */
    fx_write(&f, 21ull * B, S);
    s = fx_stats(&f);
    TF_EQ_U64(s.rmw_ops, 2);
    TF_EQ_U64(s.cow_copies, 2);
    TF_EQ_U64(s.base_read_ops, 6);

    /* 7. A partial write into a redirected block: merged in place, no base read. */
    fx_write(&f, 20ull * B + 3ull * S, S);
    s = fx_stats(&f);
    TF_EQ_U64(s.rmw_ops, 3);
    TF_EQ_U64(s.cow_copies, 2);
    TF_EQ_U64(s.blocks_rewritten, 1);
    TF_EQ_U64(s.base_read_ops, 6);
    TF_EQ_U64(s.overlay_write_ops, 5);

    /* 8. flush and discard. */
    TF_OK(dmsfz_engine_flush(f.r.engine));
    TF_OK(dmsfz_engine_discard(f.r.engine, 10ull * B, B));
    model_discard(&f.m, 10ull * B, B, 0);
    s = fx_stats(&f);
    TF_EQ_U64(s.flushes, 1);
    TF_EQ_U64(s.discards, 1);
    TF_EQ_U64(s.discard_bytes, B);
    TF_EQ_U64(s.blocks_discarded, 1);

    /* 9. Rejections are counted, nothing else moves. */
    TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_read(f.r.engine, f.m.vsize, scratch, S));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_write(f.r.engine, 1, scratch, S));
    s = fx_stats(&f);
    TF_EQ_U64(s.rejected_invalid, 2);
    TF_EQ_U64(s.rejected_full, 0);
    TF_EQ_U64(s.base_read_errors + s.overlay_io_errors + s.nomem_errors + s.flush_errors, 0);

    os = fx_status(&f);
    TF_EQ_U64(os.used_blocks, 6);
    TF_EQ_U64(os.max_blocks, 256);
    TF_EQ_U64(os.limit_blocks, 256);
    TF_EQ_U64(os.available_blocks, 250);
    TF_EQ_U64(os.used_bytes, 6ull * B);
    TF_EQ_U64(os.available_bytes, 250ull * B);
    TF_EQ_U64(os.level, DMSFZ_LEVEL_NORMAL);
    TF_EQ_U64(os.exhausted, 0);
    TF_CHECK(os.map_memory_bytes > 0);
    TF_CHECK(os.backend_memory_bytes > 0);
    TF_CHECK(model_verify(&f.m, &f.r, 1));
    fx_close(&f);
}

static void engine_latency_hooks(void)
{
    rig_params p;
    fixture f;
    dmsfz_engine_stats s;
    uint8_t buf[4096];
    uint64_t sum;
    unsigned i;

    tf_set_context("latency statistics");
    rig_params_default(&p);
    p.use_clock = 1;
    fx_open(&f, &p, 0xEB00);

    memset(buf, 7, sizeof(buf));
    for (i = 0; i < 3; i++) {
        TF_OK(dmsfz_engine_read(f.r.engine, i * 4096ull, buf, sizeof(buf)));
    }
    TF_OK(dmsfz_engine_write(f.r.engine, 8192, buf, sizeof(buf)));
    TF_OK(dmsfz_engine_write(f.r.engine, 12288, buf, sizeof(buf)));
    TF_OK(dmsfz_engine_flush(f.r.engine));
    TF_STATUS(DMSFZ_STATUS_OUT_OF_RANGE, dmsfz_engine_read(f.r.engine, f.m.vsize, buf, 512)); /* failures count too */

    s = fx_stats(&f);
    TF_EQ_U64(s.read_latency.count, 4);
    TF_EQ_U64(s.write_latency.count, 2);
    TF_EQ_U64(s.flush_latency.count, 1);
    TF_EQ_U64(f.r.latency_calls[DMSFZ_OP_READ], 4);
    TF_EQ_U64(f.r.latency_calls[DMSFZ_OP_WRITE], 2);
    TF_EQ_U64(f.r.latency_calls[DMSFZ_OP_FLUSH], 1);
    sum = 0;
    for (i = 0; i < DMSFZ_LATENCY_BUCKETS; i++) {
        sum += s.read_latency.buckets[i];
    }
    TF_EQ_U64(sum, s.read_latency.count);
    sum = 0;
    for (i = 0; i < DMSFZ_LATENCY_BUCKETS; i++) {
        sum += s.write_latency.buckets[i];
    }
    TF_EQ_U64(sum, s.write_latency.count);
    TF_CHECK(s.read_latency.total_ns >= s.read_latency.max_ns);
    TF_CHECK(s.write_latency.total_ns >= s.write_latency.max_ns);
    fx_close(&f);
}

static void engine_zero_length_and_null(void)
{
    rig_params p;
    fixture f;
    uint8_t b[512];

    tf_set_context("zero length / NULL handling");
    rig_params_default(&p);
    fx_open(&f, &p, 0xEC00);

    TF_OK(dmsfz_engine_read(f.r.engine, 0, NULL, 0));
    TF_OK(dmsfz_engine_write(f.r.engine, 0, NULL, 0));
    TF_OK(dmsfz_engine_read(f.r.engine, 4096, b, 0));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_read(NULL, 0, b, 512));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_write(NULL, 0, b, 512));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_flush(NULL));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_discard(NULL, 0, 512));
    TF_EQ_U64(fx_status(&f).used_blocks, 0);
    dmsfz_engine_destroy(NULL); /* must be a no-op */
    dmsfz_engine_get_stats(NULL, NULL);
    dmsfz_engine_get_overlay_status(NULL, NULL);
    TF_CHECK(dmsfz_engine_is_redirected(NULL, 0) == 0);
    TF_CHECK(dmsfz_engine_is_redirected(f.r.engine, f.m.vsize) == 0);
    fx_close(&f);
}

/* ---- a 2 TiB volume: nothing proportional to the volume size is allocated ----- */

typedef struct big_write {
    uint64_t off;
    size_t len;
    uint64_t seed;
} big_write;

/* Expected content of [off, off+len): the synthetic baseline overlaid with the writes. */
static void big_expected(const big_write *w, size_t nw, uint64_t base_seed, uint64_t off, size_t len, uint8_t *out)
{
    size_t i;
    uint8_t tmp[16384];

    tp_pattern(base_seed, off, out, len);
    for (i = 0; i < nw; i++) {
        uint64_t lo = w[i].off > off ? w[i].off : off;
        uint64_t hi = (w[i].off + w[i].len) < (off + len) ? (w[i].off + w[i].len) : (off + len);
        if (lo < hi) {
            tp_pattern(w[i].seed, lo, tmp, (size_t)(hi - lo));
            memcpy(out + (lo - off), tmp, (size_t)(hi - lo));
        }
    }
}

static void engine_2tib_sparse_volume(void)
{
    enum { NW = 400 };
    const uint64_t TIB2 = 2ull << 40;
    const uint32_t B = 4096;
    rig r;
    rig_params p;
    tf_rng rng;
    static big_write writes[NW];
    uint64_t expect_blocks = 0;
    dmsfz_overlay_status os;
    dmsfz_engine_stats s;
    LARGE_INTEGER f;
    LARGE_INTEGER t0;
    LARGE_INTEGER t1;
    uint8_t *buf;
    uint8_t *exp;
    int i;

    tf_set_context("2 TiB volume, synthetic base, 256 MiB RAM overlay");
    rig_params_default(&p);
    p.volume_size = TIB2;
    p.base_kind = TP_BASE_SYNTH;
    p.overlay_max = 256u << 20;
    TF_CHECK(rig_setup(&r, &p));
    TF_OK(rig_open_engine(&r));
    tf_rng_seed(&rng, tf_derive_seed(0xED00));

    /* Creation allocated nothing proportional to the volume. */
    dmsfz_engine_get_overlay_status(r.engine, &os);
    TF_CHECK_MSG(os.map_memory_bytes < 16384u, "map memory at creation: %llu", (unsigned long long)os.map_memory_bytes);
    TF_CHECK(r.env.live_bytes < 200000);
    TF_EQ_U64(os.max_blocks, 65536);
    TF_EQ_U64(os.used_blocks, 0);

    buf = (uint8_t *)malloc(1u << 20);
    exp = (uint8_t *)malloc(1u << 20);
    TF_CHECK(buf != NULL && exp != NULL);

    /* 400 scattered writes, one per ~5 GiB region of the volume. */
    for (i = 0; i < NW; i++) {
        uint64_t region = ((TIB2 / NW) * (uint64_t)i) & ~((1ull << 20) - 1u);
        uint64_t off = region + 512ull * tf_rng_below(&rng, 2000);
        size_t len = (size_t)(512u * tf_rng_range(&rng, 1, 32));

        writes[i].off = off;
        writes[i].len = len;
        writes[i].seed = tf_derive_seed(0xED10 + (uint64_t)i);
        tp_pattern(writes[i].seed, off, buf, len);
        TF_OK(dmsfz_engine_write(r.engine, off, buf, len));
        expect_blocks += (off + len - 1u) / B - off / B + 1u;
    }
    dmsfz_engine_get_overlay_status(r.engine, &os);
    TF_EQ_U64(os.used_blocks, expect_blocks);
    TF_CHECK_MSG(os.map_memory_bytes < 4u << 20, "map memory for 400 scattered writes: %llu",
                 (unsigned long long)os.map_memory_bytes);
    tf_note("2 TiB volume: %llu redirected blocks cost %llu bytes of map + bitmap memory",
            (unsigned long long)expect_blocks, (unsigned long long)os.map_memory_bytes);

    /* Every write reads back, with baseline all around it. */
    for (i = 0; i < NW; i++) {
        uint64_t lo = writes[i].off & ~(uint64_t)(B - 1u);
        size_t n = (size_t)(((writes[i].off + writes[i].len + B - 1u) & ~(uint64_t)(B - 1u)) - lo) + 2u * B;
        lo -= lo >= B ? B : 0;
        big_expected(writes, NW, r.p.base_seed, lo, n, exp);
        TF_OK(dmsfz_engine_read(r.engine, lo, buf, n));
        TF_CHECK_MSG(memcmp(buf, exp, n) == 0, "write %d does not read back correctly", i);
    }
    /* Random reads anywhere in the 2 TiB: baseline, except where a write landed. */
    for (i = 0; i < 300; i++) {
        uint64_t off = 512ull * tf_rng_below(&rng, TIB2 / 512u - 129u);
        size_t len = (size_t)(512u * tf_rng_range(&rng, 1, 128));
        big_expected(writes, NW, r.p.base_seed, off, len, exp);
        TF_OK(dmsfz_engine_read(r.engine, off, buf, len));
        TF_CHECK_MSG(memcmp(buf, exp, len) == 0, "random read at %llu differs", (unsigned long long)off);
    }

    /* Discarding the whole 2 TiB must not take time proportional to 512 Mi blocks. */
    QueryPerformanceFrequency(&f);
    QueryPerformanceCounter(&t0);
    TF_OK(dmsfz_engine_discard(r.engine, 0, TIB2));
    QueryPerformanceCounter(&t1);
    {
        double ms = (double)(t1.QuadPart - t0.QuadPart) * 1000.0 / (double)f.QuadPart;
        tf_note("discard of the whole 2 TiB volume: %.2f ms", ms);
        TF_CHECK_MSG(ms < 3000.0, "whole-volume discard took %.0f ms", ms);
    }
    dmsfz_engine_get_overlay_status(r.engine, &os);
    dmsfz_engine_get_stats(r.engine, &s);
    TF_EQ_U64(os.used_blocks, 0);
    TF_EQ_U64(s.blocks_discarded, expect_blocks);
    for (i = 0; i < NW; i += 37) {
        tp_pattern(r.p.base_seed, writes[i].off, exp, writes[i].len);
        TF_OK(dmsfz_engine_read(r.engine, writes[i].off, buf, writes[i].len));
        TF_CHECK(memcmp(buf, exp, writes[i].len) == 0); /* back to the baseline */
    }
    free(buf);
    free(exp);
    TF_CHECK(rig_teardown(&r) == 0);
}

void register_engine_tests(void)
{
    TF_REGISTER(engine_read_through);
    TF_REGISTER(engine_write_redirect);
    TF_REGISTER(engine_partial_block_rmw);
    TF_REGISTER(engine_multi_block_span);
    TF_REGISTER(engine_misaligned_rejected);
    TF_REGISTER(engine_eov_edges);
    TF_REGISTER(engine_discard_semantics);
    TF_REGISTER(engine_discard_noop_flag);
    TF_REGISTER(engine_flush);
    TF_REGISTER(engine_short_last_block);
    TF_REGISTER(engine_stats_and_coalescing);
    TF_REGISTER(engine_latency_hooks);
    TF_REGISTER(engine_zero_length_and_null);
    TF_REGISTER(engine_2tib_sparse_volume);
}
