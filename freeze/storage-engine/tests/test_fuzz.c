/*
 * Model-based randomised testing: random reads, writes, discards, flushes and
 * invalid requests are applied to the engine and to a trivial shadow buffer;
 * the two must agree on every read, on the redirected-block bookkeeping and on
 * the final full-volume comparison.  The baseline hash must never change.
 */
#include <stdlib.h>
#include <string.h>

#include "test_model.h"

typedef struct fuzz_cfg {
    const char *name;
    uint32_t sector;
    uint32_t block;
    uint32_t stripes;
    int overlay;
    int base;
    uint64_t volume;
    uint64_t limit_blocks; /* 0 = the overlay can hold the whole volume */
    int ops;
} fuzz_cfg;

static void pick_range(tf_rng *rng, const model *m, uint32_t cap_blocks, uint64_t *off, size_t *len)
{
    const uint64_t nsec = m->vsize / m->sector;
    const uint64_t spb = m->block / m->sector;
    uint64_t kind = tf_rng_below(rng, 100);
    uint64_t n;
    uint64_t s0;

    if (kind < 60) {
        n = tf_rng_range(rng, 1, 8);
    } else if (kind < 85) {
        n = tf_rng_range(rng, 1, 4 * spb);
    } else if (kind < 95) {
        n = tf_rng_range(rng, 1, 70 * spb);
    } else {
        n = tf_rng_range(rng, 1, nsec);
    }
    if (cap_blocks != 0 && n > (uint64_t)cap_blocks * spb) {
        n = tf_rng_range(rng, 1, (uint64_t)cap_blocks * spb);
    }
    if (n > nsec) {
        n = nsec;
    }
    s0 = tf_rng_below(rng, nsec - n + 1);
    if (tf_rng_below(rng, 100) < 40) {
        /* Hug block boundaries: that is where the interesting cases live. */
        uint64_t aligned = (s0 / spb) * spb;
        uint64_t jitter = tf_rng_below(rng, 3) == 0 ? 1 : 0;
        if (aligned + jitter + n <= nsec) {
            s0 = aligned + jitter;
        }
    }
    *off = s0 * m->sector;
    *len = (size_t)(n * m->sector);
}

static uint64_t count_unmapped(const model *m, uint64_t off, size_t len)
{
    uint64_t b;
    uint64_t n = 0;

    for (b = off / m->block; b <= (off + len - 1u) / m->block; b++) {
        n += m->mapped[b] ? 0u : 1u;
    }
    return n;
}

static dmsfz_status expected_write_status(const model *m, uint64_t limit_blocks, uint64_t off, size_t len)
{
    if (limit_blocks == 0) {
        return DMSFZ_STATUS_OK;
    }
    if (m->mapped_count >= limit_blocks) {
        return DMSFZ_STATUS_OVERLAY_FULL; /* exhausted: even rewrites are refused */
    }
    if (count_unmapped(m, off, len) > limit_blocks - m->mapped_count) {
        return DMSFZ_STATUS_OVERLAY_FULL;
    }
    return DMSFZ_STATUS_OK;
}

static void fuzz_run(const fuzz_cfg *c, uint64_t seed)
{
    rig r;
    rig_params p;
    model m;
    tf_rng rng;
    uint8_t *buf;
    int op;
    int ops = tf_long_mode ? c->ops * 3 : c->ops;
    uint64_t full_hits = 0;
    uint64_t counts[8] = { 0 };
    const uint32_t cap_blocks = c->limit_blocks != 0 ? 60u : 0u;

    tf_set_context("fuzz '%s' seed=0x%016llx", c->name, (unsigned long long)seed);
    rig_params_default(&p);
    p.sector_size = c->sector;
    p.block_size = c->block;
    p.stripes = c->stripes;
    p.overlay_kind = c->overlay;
    p.base_kind = c->base;
    p.volume_size = c->volume;
    p.overlay_max = c->limit_blocks != 0 ? c->limit_blocks * c->block : 0;
    p.base_seed = seed ^ 0xBA5Eull;
    TF_CHECK(rig_setup(&r, &p));
    TF_OK(rig_open_engine(&r));
    TF_CHECK(model_init(&m, &r));
    tf_rng_seed(&rng, seed);
    buf = (uint8_t *)malloc((size_t)m.vsize);
    TF_CHECK(buf != NULL);

    for (op = 0; op < ops; op++) {
        uint64_t pick = tf_rng_below(&rng, 100);
        uint64_t off;
        size_t len;
        dmsfz_status st;

        tf_set_context("fuzz '%s' seed=0x%016llx op #%d", c->name, (unsigned long long)seed, op);

        if (pick < 35) { /* read */
            pick_range(&rng, &m, 0, &off, &len);
            st = dmsfz_engine_read(r.engine, off, buf, len);
            TF_STATUS(DMSFZ_STATUS_OK, st);
            if (memcmp(buf, m.shadow + off, len) != 0) {
                size_t i = 0;
                while (buf[i] == m.shadow[off + i]) {
                    i++;
                }
                tf_fail(__FILE__, __LINE__, "read(%llu, %zu) differs from the model at volume offset %llu",
                        (unsigned long long)off, len, (unsigned long long)(off + i));
            }
            counts[0]++;
        } else if (pick < 80) { /* write: arbitrary, single sector, or block-aligned */
            uint64_t style = tf_rng_below(&rng, 100);
            dmsfz_status want;

            if (style < 18) {
                off = tf_rng_below(&rng, m.vsize / m.sector) * m.sector;
                len = m.sector;
            } else if (style < 38) {
                uint64_t b0 = tf_rng_below(&rng, m.nblocks);
                uint64_t nb = tf_rng_range(&rng, 1, cap_blocks != 0 ? 8u : 6u);
                off = b0 * m.block;
                len = (size_t)(nb * m.block);
                if (off + len > m.vsize) {
                    len = (size_t)(m.vsize - off);
                }
            } else {
                pick_range(&rng, &m, cap_blocks, &off, &len);
            }
            tf_rng_fill(&rng, buf, len);
            want = expected_write_status(&m, c->limit_blocks, off, len);
            st = dmsfz_engine_write(r.engine, off, buf, len);
            if (st != want) {
                tf_fail(__FILE__, __LINE__, "write(%llu, %zu): got %s, model expects %s (mapped=%llu limit=%llu)",
                        (unsigned long long)off, len, dmsfz_status_string(st), dmsfz_status_string(want),
                        (unsigned long long)m.mapped_count, (unsigned long long)c->limit_blocks);
            }
            if (st == DMSFZ_STATUS_OK) {
                model_write(&m, off, buf, len);
                counts[1]++;
            } else {
                full_hits++;
            }
        } else if (pick < 88) { /* discard */
            pick_range(&rng, &m, 0, &off, &len);
            TF_OK(dmsfz_engine_discard(r.engine, off, len));
            model_discard(&m, off, len, 0);
            counts[2]++;
        } else if (pick < 91) { /* flush */
            TF_OK(dmsfz_engine_flush(r.engine));
            counts[3]++;
        } else if (pick < 97) { /* invalid requests: must be rejected without any effect */
            uint32_t kind = (uint32_t)tf_rng_below(&rng, 3);
            uint32_t what = (uint32_t)tf_rng_below(&rng, 4);
            dmsfz_status expect = DMSFZ_STATUS_INVALID_PARAMETER;

            len = m.sector;
            off = tf_rng_below(&rng, m.vsize / m.sector) * m.sector;
            if (what == 0) { /* misaligned offset (alignment is reported before range) */
                off += 1u + tf_rng_below(&rng, m.sector - 1u);
            } else if (what == 1) { /* misaligned length */
                len = m.sector * (size_t)tf_rng_range(&rng, 1, 3) + 1u + (size_t)tf_rng_below(&rng, m.sector - 1u);
            } else if (what == 2) { /* straddles the end of the volume */
                off = m.vsize - m.sector * tf_rng_below(&rng, 3);
                len = m.sector * (size_t)tf_rng_range(&rng, 3, 6);
                expect = DMSFZ_STATUS_OUT_OF_RANGE;
            } else { /* starts at or beyond the end */
                off = m.vsize + m.sector * tf_rng_below(&rng, 5);
                expect = DMSFZ_STATUS_OUT_OF_RANGE;
            }
            if (kind == 0) {
                st = dmsfz_engine_read(r.engine, off, buf, len);
            } else if (kind == 1) {
                tf_rng_fill(&rng, buf, len);
                st = dmsfz_engine_write(r.engine, off, buf, len);
            } else {
                st = dmsfz_engine_discard(r.engine, off, len);
            }
            if (st != expect) {
                tf_fail(__FILE__, __LINE__, "invalid request (off=%llu len=%zu kind=%u): got %s, expected %s",
                        (unsigned long long)off, len, kind, dmsfz_status_string(st), dmsfz_status_string(expect));
            }
            counts[4]++;
        } else { /* full consistency check */
            TF_CHECK(model_verify(&m, &r, 1));
            counts[5]++;
        }
    }

    tf_set_context("fuzz '%s' seed=0x%016llx final verification", c->name, (unsigned long long)seed);
    TF_CHECK(model_verify(&m, &r, 1));
    if (c->limit_blocks != 0) {
        dmsfz_overlay_status os;
        dmsfz_engine_get_overlay_status(r.engine, &os);
        TF_CHECK(os.used_blocks <= c->limit_blocks);
        TF_CHECK_MSG(full_hits > 0, "limited-overlay fuzz never reached OVERLAY_FULL (not exercising exhaustion)");
    }
    rig_check_base_untouched(&r);
    if (tf_verbose) {
        tf_note("seed 0x%016llx: %d ops (reads %llu, writes %llu, discards %llu, flushes %llu, invalid %llu, "
                "verifies %llu, FULL %llu)",
                (unsigned long long)seed, ops, (unsigned long long)counts[0], (unsigned long long)counts[1],
                (unsigned long long)counts[2], (unsigned long long)counts[3], (unsigned long long)counts[4],
                (unsigned long long)counts[5], (unsigned long long)full_hits);
    }
    free(buf);
    model_free(&m);
    TF_CHECK(rig_teardown(&r) == 0);
}

static void run_group(const fuzz_cfg *cfgs, size_t ncfgs, uint64_t salt_base)
{
    size_t i;
    int k;
    int seeds = tf_long_mode ? 8 : 3;

    for (i = 0; i < ncfgs; i++) {
        for (k = 0; k < seeds; k++) {
            uint64_t seed = tf_derive_seed(salt_base + i * 64u + (uint64_t)k);
            tf_note("%-34s seed 0x%016llx", cfgs[i].name, (unsigned long long)seed);
            fuzz_run(&cfgs[i], seed);
        }
    }
}

static const fuzz_cfg k_ram_cfgs[] = {
    { "ram/mem 512/4K stripes=64", 512, 4096, 64, RIG_OVL_RAM, TP_BASE_MEM, 4u << 20, 0, 3000 },
    { "ram/mem 512/64K stripes=4", 512, 65536, 4, RIG_OVL_RAM, TP_BASE_MEM, (4u << 20) + 7u * 512u, 0, 3000 },
    { "ram/mem 4096/4K stripes=1", 4096, 4096, 1, RIG_OVL_RAM, TP_BASE_MEM, 4u << 20, 0, 2500 },
    { "ram/mem 4096/64K stripes=2", 4096, 65536, 2, RIG_OVL_RAM, TP_BASE_MEM, (4u << 20) + 3u * 4096u, 0, 2500 },
    { "ram/file-base 512/4K stripes=16", 512, 4096, 16, RIG_OVL_RAM, TP_BASE_FILE, 4u << 20, 0, 2000 },
    /* the extreme block sizes: one sector per block, and 1 MiB blocks with a short final block */
    { "ram/mem 512/512 stripes=16", 512, 512, 16, RIG_OVL_RAM, TP_BASE_MEM, 2u << 20, 0, 2500 },
    { "ram/mem 4096/1M stripes=8", 4096, 1u << 20, 8, RIG_OVL_RAM, TP_BASE_MEM, (8u << 20) + 3u * 4096u, 0, 2000 },
};

static const fuzz_cfg k_file_cfgs[] = {
    { "file-like/mem 512/4K stripes=64", 512, 4096, 64, RIG_OVL_MEMFILE, TP_BASE_MEM, 4u << 20, 0, 3000 },
    { "file-like/mem 512/64K stripes=8", 512, 65536, 8, RIG_OVL_MEMFILE, TP_BASE_MEM, (4u << 20) + 11u * 512u, 0, 3000 },
    { "file-like/mem 4096/4K stripes=64", 4096, 4096, 64, RIG_OVL_MEMFILE, TP_BASE_MEM, 4u << 20, 0, 2500 },
    { "file-like/file-base 512/4K stripes=4", 512, 4096, 4, RIG_OVL_MEMFILE, TP_BASE_FILE, 4u << 20, 0, 2000 },
    { "file-like/mem 512/512 stripes=64", 512, 512, 64, RIG_OVL_MEMFILE, TP_BASE_MEM, 2u << 20, 0, 2500 },
};

static const fuzz_cfg k_real_cfgs[] = {
    { "real files 512/4K stripes=64", 512, 4096, 64, RIG_OVL_WINFILE, TP_BASE_FILE, 8u << 20, 0, 2000 },
    { "real files 512/64K stripes=8", 512, 65536, 8, RIG_OVL_WINFILE, TP_BASE_FILE, (8u << 20) + 9u * 512u, 0, 1500 },
    { "real overlay/mem base 4096/4K", 4096, 4096, 64, RIG_OVL_WINFILE, TP_BASE_MEM, 4u << 20, 0, 1500 },
};

static const fuzz_cfg k_limited_cfgs[] = {
    { "limited ram 512/4K limit=100", 512, 4096, 64, RIG_OVL_RAM, TP_BASE_MEM, 4u << 20, 100, 3000 },
    { "limited file-like 4096/4K limit=40", 4096, 4096, 64, RIG_OVL_MEMFILE, TP_BASE_MEM, 4u << 20, 40, 2500 },
    { "limited ram 512/64K limit=7", 512, 65536, 64, RIG_OVL_RAM, TP_BASE_MEM, 4u << 20, 7, 2500 },
    { "limited real file 512/4K limit=150", 512, 4096, 64, RIG_OVL_WINFILE, TP_BASE_FILE, 4u << 20, 150, 1500 },
};

static void fuzz_ram_overlay(void)
{
    run_group(k_ram_cfgs, sizeof(k_ram_cfgs) / sizeof(k_ram_cfgs[0]), 0xF000);
}

static void fuzz_file_like_overlay(void)
{
    run_group(k_file_cfgs, sizeof(k_file_cfgs) / sizeof(k_file_cfgs[0]), 0xF100);
}

static void fuzz_real_files(void)
{
    run_group(k_real_cfgs, sizeof(k_real_cfgs) / sizeof(k_real_cfgs[0]), 0xF200);
}

static void fuzz_limited_overlay(void)
{
    run_group(k_limited_cfgs, sizeof(k_limited_cfgs) / sizeof(k_limited_cfgs[0]), 0xF300);
}

void register_fuzz_tests(void)
{
    TF_REGISTER(fuzz_ram_overlay);
    TF_REGISTER(fuzz_file_like_overlay);
    TF_REGISTER(fuzz_real_files);
    TF_REGISTER(fuzz_limited_overlay);
}
