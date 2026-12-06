/*
 * Fault injection: allocation failures (every Nth allocation, and a single
 * failure at every position of a workload), overlay-backend write failures
 * (clean and torn), base read failures, flush failures, failures while the
 * disk overlay is being created.
 *
 * After any failure the engine must (a) report a defined status, (b) leave each
 * sector of the affected range with either its old or its new content, (c) keep
 * its redirected-block map and slot accounting consistent, (d) leak nothing,
 * and (e) never have touched the baseline.
 */
#include <stdlib.h>
#include <string.h>

#include "test_model.h"

typedef struct faults {
    LONG64 env_every, env_at, env_from;
    LONG64 mf_write_at, mf_write_every, mf_read_at, mf_flush_at, mf_tear_at;
    size_t mf_tear_bytes;
    int mf_tear_fill;
    int mf_all_writes, mf_all_reads, mf_all_flushes;
    LONG64 base_at, base_every, base_from;
} faults;

static void faults_save_clear(rig *r, faults *f)
{
    f->env_every = r->env.fail_every;
    f->env_at = r->env.fail_at;
    f->env_from = r->env.fail_from;
    f->mf_write_at = r->memfile.fail_write_at;
    f->mf_write_every = r->memfile.fail_write_every;
    f->mf_read_at = r->memfile.fail_read_at;
    f->mf_flush_at = r->memfile.fail_flush_at;
    f->mf_tear_at = r->memfile.tear_at;
    f->mf_tear_bytes = r->memfile.tear_bytes;
    f->mf_tear_fill = r->memfile.tear_fill;
    f->mf_all_writes = r->memfile.fail_all_writes;
    f->mf_all_reads = r->memfile.fail_all_reads;
    f->mf_all_flushes = r->memfile.fail_all_flushes;
    f->base_at = r->base.fail_at;
    f->base_every = r->base.fail_every;
    f->base_from = r->base.fail_from;

    tp_env_clear_faults(&r->env);
    if (r->p.overlay_kind == RIG_OVL_MEMFILE) {
        tp_memfile_clear_faults(&r->memfile);
    }
    tp_base_clear_faults(&r->base);
}

static void faults_restore(rig *r, const faults *f)
{
    r->env.fail_every = f->env_every;
    r->env.fail_at = f->env_at;
    r->env.fail_from = f->env_from;
    r->memfile.fail_write_at = f->mf_write_at;
    r->memfile.fail_write_every = f->mf_write_every;
    r->memfile.fail_read_at = f->mf_read_at;
    r->memfile.fail_flush_at = f->mf_flush_at;
    r->memfile.tear_at = f->mf_tear_at;
    r->memfile.tear_bytes = f->mf_tear_bytes;
    r->memfile.tear_fill = f->mf_tear_fill;
    r->memfile.fail_all_writes = f->mf_all_writes;
    r->memfile.fail_all_reads = f->mf_all_reads;
    r->memfile.fail_all_flushes = f->mf_all_flushes;
    r->base.fail_at = f->base_at;
    r->base.fail_every = f->base_every;
    r->base.fail_from = f->base_from;
}

static int is_allowed_write_failure(dmsfz_status st)
{
    return st == DMSFZ_STATUS_INSUFFICIENT_RESOURCES || st == DMSFZ_STATUS_OVERLAY_IO_ERROR ||
           st == DMSFZ_STATUS_BASE_IO_ERROR;
}

/* Set by tests whose injected failure garbles the tail of an in-place update (a partially
 * programmed block): sectors of blocks that were ALREADY redirected may then hold anything. */
static int g_garbage_ok_in_place = 0;

/* After a failed write (injection disabled by the caller): every sector of the range
 * must hold its old or its new content; adopt whatever the engine now holds.  Blocks that
 * were not redirected before the write can never be affected beyond old/new. */
static void resync_after_failure(rig *r, model *m, uint64_t off, size_t len, const uint8_t *newdata)
{
    uint64_t so;
    uint64_t b;
    uint8_t *got = (uint8_t *)malloc(m->sector);

    TF_CHECK(got != NULL);
    for (so = off; so < off + len; so += m->sector) {
        const uint8_t *oldp = m->shadow + so;
        const uint8_t *newp = newdata + (so - off);
        int was_mapped = m->mapped[so / m->block] != 0;

        TF_OK(dmsfz_engine_read(r->engine, so, got, m->sector));
        if (memcmp(got, newp, m->sector) != 0 && memcmp(got, oldp, m->sector) != 0 &&
            !(g_garbage_ok_in_place && was_mapped)) {
            free(got);
            tf_fail(__FILE__, __LINE__,
                    "after a failed write, sector at volume offset %llu holds neither old nor new data",
                    (unsigned long long)so);
        }
        memcpy(m->shadow + so, got, m->sector);
    }
    free(got);
    for (b = off / m->block; b <= (off + len - 1u) / m->block; b++) {
        model_resync_block(m, r, b);
    }
}

typedef struct wl_result {
    uint64_t ok_writes;
    uint64_t failed_writes;
    uint64_t failed_reads;
    uint64_t failed_flushes;
} wl_result;

static void fault_workload(rig *r, model *m, tf_rng *rng, int ops, wl_result *res)
{
    uint8_t *buf = (uint8_t *)malloc((size_t)m->vsize);
    int i;

    TF_CHECK(buf != NULL);
    for (i = 0; i < ops; i++) {
        uint64_t pick = tf_rng_below(rng, 100);
        uint64_t off;
        size_t len;
        dmsfz_status st;

        if (pick < 50) {
            uint64_t style = tf_rng_below(rng, 10);
            if (style < 4) {
                off = tf_rng_below(rng, m->vsize / m->sector) * m->sector;
                len = m->sector;
            } else if (style < 7) {
                model_rand_range(rng, m, &off, &len, 4u * m->block / m->sector);
            } else {
                model_rand_range(rng, m, &off, &len, 20u * m->block / m->sector);
            }
            tf_rng_fill(rng, buf, len);
            st = dmsfz_engine_write(r->engine, off, buf, len);
            if (st == DMSFZ_STATUS_OK) {
                model_write(m, off, buf, len);
                res->ok_writes++;
            } else {
                faults saved;
                if (!is_allowed_write_failure(st)) {
                    free(buf);
                    tf_fail(__FILE__, __LINE__, "write(%llu,%zu) failed with unexpected status %s",
                            (unsigned long long)off, len, dmsfz_status_string(st));
                }
                faults_save_clear(r, &saved);
                resync_after_failure(r, m, off, len, buf);
                faults_restore(r, &saved);
                res->failed_writes++;
            }
        } else if (pick < 75) {
            model_rand_range(rng, m, &off, &len, 20u * m->block / m->sector);
            st = dmsfz_engine_read(r->engine, off, buf, len);
            if (st == DMSFZ_STATUS_OK) {
                if (memcmp(buf, m->shadow + off, len) != 0) {
                    free(buf);
                    tf_fail(__FILE__, __LINE__, "read(%llu,%zu) differs from the model", (unsigned long long)off, len);
                }
            } else {
                if (st != DMSFZ_STATUS_BASE_IO_ERROR && st != DMSFZ_STATUS_OVERLAY_IO_ERROR) {
                    free(buf);
                    tf_fail(__FILE__, __LINE__, "read failed with unexpected status %s", dmsfz_status_string(st));
                }
                res->failed_reads++;
            }
        } else if (pick < 88) {
            model_rand_range(rng, m, &off, &len, 30u * m->block / m->sector);
            /* Discard needs no memory and no I/O, so it cannot fail even under injection. */
            TF_OK(dmsfz_engine_discard(r->engine, off, len));
            model_discard(m, off, len, 0);
        } else {
            st = dmsfz_engine_flush(r->engine);
            if (st != DMSFZ_STATUS_OK) {
                TF_STATUS(DMSFZ_STATUS_OVERLAY_IO_ERROR, st);
                res->failed_flushes++;
            }
        }
    }
    free(buf);
}

static void finish_and_verify(rig *r, model *m)
{
    faults saved;

    faults_save_clear(r, &saved);
    TF_CHECK(model_verify(m, r, 1)); /* includes used_blocks == number of redirected blocks */
    rig_check_base_untouched(r);
}

static int overlays[2] = { RIG_OVL_RAM, RIG_OVL_MEMFILE };

/* ---- allocation failures: every Nth allocation ------------------------------- */

static void fault_alloc_every_nth(void)
{
    static const LONG64 periods[] = { 1, 2, 3, 4, 5, 7, 11, 13, 17, 23, 31, 47 };
    size_t pi;
    int oi;

    for (oi = 0; oi < 2; oi++) {
        for (pi = 0; pi < sizeof(periods) / sizeof(periods[0]); pi++) {
            rig r;
            rig_params p;
            model m;
            tf_rng rng;
            wl_result res;

            rig_params_default(&p);
            p.overlay_kind = overlays[oi];
            p.volume_size = 2u << 20;
            p.ram_chunk_bytes = 64u << 10; /* many chunk allocations */
            tf_set_context("overlay=%s, every %lld-th allocation fails", oi == 0 ? "ram" : "file-like",
                           (long long)periods[pi]);
            TF_CHECK(rig_setup(&r, &p));
            TF_OK(rig_open_engine(&r));
            TF_CHECK(model_init(&m, &r));
            tf_rng_seed(&rng, tf_derive_seed(0xFA00 + (uint64_t)oi * 100 + pi));
            memset(&res, 0, sizeof(res));

            r.env.fail_every = periods[pi];
            fault_workload(&r, &m, &rng, 600, &res);
            r.env.fail_every = 0;
            finish_and_verify(&r, &m);
            if (periods[pi] <= 5) {
                TF_CHECK_MSG(res.failed_writes > 0, "the injection never caused a failed write");
            }
            model_free(&m);
            TF_CHECK(rig_teardown(&r) == 0); /* no leaks, no bad frees */
        }
    }
}

/* ---- allocation failures: one failure at every position ----------------------- */

static void run_single_alloc_failure(int overlay, uint64_t seed, LONG64 *attempts_out, LONG64 fail_k)
{
    rig r;
    rig_params p;
    model m;
    tf_rng rng;
    wl_result res;
    LONG64 start;

    rig_params_default(&p);
    p.overlay_kind = overlay;
    p.volume_size = 2u << 20;
    p.ram_chunk_bytes = 64u << 10;
    TF_CHECK(rig_setup(&r, &p));
    TF_OK(rig_open_engine(&r));
    TF_CHECK(model_init(&m, &r));
    tf_rng_seed(&rng, seed);
    memset(&res, 0, sizeof(res));
    start = tp_env_attempts(&r.env);
    if (fail_k > 0) {
        r.env.fail_at = start + fail_k;
    }
    fault_workload(&r, &m, &rng, 120, &res);
    if (attempts_out != NULL) {
        *attempts_out = tp_env_attempts(&r.env) - start;
    }
    r.env.fail_at = 0;
    finish_and_verify(&r, &m);
    model_free(&m);
    TF_CHECK(rig_teardown(&r) == 0);
}

static void fault_alloc_at_every_position(void)
{
    int oi;

    for (oi = 0; oi < 2; oi++) {
        LONG64 total = 0;
        LONG64 k;
        uint64_t seed = tf_derive_seed(0xFB00 + (uint64_t)oi);

        tf_set_context("overlay=%s, calibration run", oi == 0 ? "ram" : "file-like");
        run_single_alloc_failure(overlays[oi], seed, &total, 0);
        TF_CHECK_MSG(total > 20, "calibration saw only %lld allocation attempts", (long long)total);
        tf_note("%s overlay: workload makes %lld allocation attempts; failing each one in turn",
                oi == 0 ? "ram" : "file-like", (long long)total);
        for (k = 1; k <= total + 3; k++) {
            tf_set_context("overlay=%s, only allocation #%lld of %lld fails", oi == 0 ? "ram" : "file-like",
                           (long long)k, (long long)total);
            run_single_alloc_failure(overlays[oi], seed, NULL, k);
        }
    }
}

/* ---- failures while creating the backend and the engine --------------------- */

static void fault_create_every_allocation(void)
{
    int oi;

    for (oi = 0; oi < 2; oi++) {
        LONG64 total = 0;
        LONG64 k;
        int failures_seen = 0;

        for (k = 0; k < 400; k++) { /* ends two runs past the last allocation */
            rig r;
            rig_params p;
            dmsfz_status st;
            LONG64 start;

            rig_params_default(&p);
            p.overlay_kind = overlays[oi];
            p.volume_size = 1u << 20;
            tf_set_context("overlay=%s, creation allocation #%lld fails", oi == 0 ? "ram" : "file-like", (long long)k);
            TF_CHECK(rig_setup(&r, &p));
            start = tp_env_attempts(&r.env);
            if (k > 0) {
                r.env.fail_at = start + k;
            }
            st = rig_open_engine(&r);
            if (k == 0) {
                TF_OK(st);
                total = tp_env_attempts(&r.env) - start;
            } else if (k <= total) {
                TF_STATUS(DMSFZ_STATUS_INSUFFICIENT_RESOURCES, st);
                TF_CHECK(r.engine == NULL);
                failures_seen++;
            } else {
                TF_OK(st); /* beyond the last allocation: nothing left to fail */
            }
            r.env.fail_at = 0;
            if (r.engine != NULL) {
                uint8_t blk[4096];
                memset(blk, 3, sizeof(blk));
                TF_OK(dmsfz_engine_write(r.engine, 4096, blk, sizeof(blk))); /* it works */
            }
            rig_check_base_untouched(&r);
            TF_CHECK(rig_teardown(&r) == 0);
            if (k > total + 2 && k > 0) {
                break;
            }
        }
        TF_CHECK_MSG(total > 5 && failures_seen == (int)total, "saw %d of %lld creation failures", failures_seen,
                     (long long)total);
    }
}

/* ---- overlay backend write failures ----------------------------------------------- */

static void fault_overlay_write_errors(void)
{
    int variant;

    for (variant = 0; variant < 3; variant++) {
        /* 0: the write fails cleanly, 1: torn after half of the sectors, 2: torn, rest of the
         * range garbled with 0xFF (a partially programmed block). */
        rig r;
        rig_params p;
        model m;
        tf_rng rng;
        wl_result res;
        LONG64 k;
        LONG64 total;
        uint64_t seed = tf_derive_seed(0xFC00 + (uint64_t)variant);

        rig_params_default(&p);
        p.overlay_kind = RIG_OVL_MEMFILE;
        p.volume_size = 2u << 20;
        tf_set_context("backend write failure variant %d (calibration)", variant);
        TF_CHECK(rig_setup(&r, &p));
        TF_OK(rig_open_engine(&r));
        TF_CHECK(model_init(&m, &r));
        tf_rng_seed(&rng, seed);
        memset(&res, 0, sizeof(res));
        {
            LONG64 w0 = r.memfile.writes;
            fault_workload(&r, &m, &rng, 120, &res);
            total = r.memfile.writes - w0;
        }
        model_free(&m);
        TF_CHECK(rig_teardown(&r) == 0);
        TF_CHECK(total > 20);

        for (k = 1; k <= total; k++) {
            tf_set_context("backend write failure variant %d: overlay write #%lld of %lld", variant, (long long)k,
                           (long long)total);
            TF_CHECK(rig_setup(&r, &p));
            TF_OK(rig_open_engine(&r));
            TF_CHECK(model_init(&m, &r));
            tf_rng_seed(&rng, seed);
            memset(&res, 0, sizeof(res));
            g_garbage_ok_in_place = (variant == 2);
            if (variant == 0) {
                tp_memfile_fail_write_in(&r.memfile, k);
            } else {
                /* Tear after a whole number of sectors (the unit a disk writes atomically). */
                tp_memfile_tear_write_in(&r.memfile, k, 512u * 3u, variant == 1 ? -1 : 0xFF);
            }
            fault_workload(&r, &m, &rng, 120, &res);
            g_garbage_ok_in_place = 0;
            TF_CHECK_MSG(res.failed_writes >= 1 || variant != 0, "write failure #%lld was never hit", (long long)k);
            finish_and_verify(&r, &m);
            model_free(&m);
            TF_CHECK(rig_teardown(&r) == 0);
        }
    }
}

/* ---- base read failures --------------------------------------------------------------- */

static void fault_base_read_errors(void)
{
    int oi;

    for (oi = 0; oi < 2; oi++) {
        rig r;
        rig_params p;
        model m;
        tf_rng rng;
        wl_result res;
        LONG64 total;
        LONG64 k;
        uint64_t seed = tf_derive_seed(0xFD00 + (uint64_t)oi);

        rig_params_default(&p);
        p.overlay_kind = overlays[oi];
        p.volume_size = 2u << 20;
        TF_CHECK(rig_setup(&r, &p));
        TF_OK(rig_open_engine(&r));
        TF_CHECK(model_init(&m, &r));
        tf_rng_seed(&rng, seed);
        memset(&res, 0, sizeof(res));
        {
            LONG64 r0 = r.base.reads;
            fault_workload(&r, &m, &rng, 150, &res);
            total = r.base.reads - r0;
        }
        model_free(&m);
        TF_CHECK(rig_teardown(&r) == 0);
        TF_CHECK(total > 20);

        for (k = 1; k <= total; k++) {
            tf_set_context("overlay=%s: base read #%lld of %lld fails", oi == 0 ? "ram" : "file-like", (long long)k,
                           (long long)total);
            TF_CHECK(rig_setup(&r, &p));
            TF_OK(rig_open_engine(&r));
            TF_CHECK(model_init(&m, &r));
            tf_rng_seed(&rng, seed);
            memset(&res, 0, sizeof(res));
            r.base.fail_at = r.base.reads + k;
            fault_workload(&r, &m, &rng, 150, &res);
            TF_CHECK_MSG(res.failed_writes + res.failed_reads >= 1, "base failure #%lld was never hit", (long long)k);
            finish_and_verify(&r, &m);
            model_free(&m);
            TF_CHECK(rig_teardown(&r) == 0);
        }

        /* A base that fails every Nth read for the whole run. */
        {
            static const LONG64 periods[] = { 1, 2, 3, 7 };
            size_t pi;
            for (pi = 0; pi < sizeof(periods) / sizeof(periods[0]); pi++) {
                tf_set_context("overlay=%s: every %lld-th base read fails", oi == 0 ? "ram" : "file-like",
                               (long long)periods[pi]);
                TF_CHECK(rig_setup(&r, &p));
                TF_OK(rig_open_engine(&r));
                TF_CHECK(model_init(&m, &r));
                tf_rng_seed(&rng, seed + pi);
                memset(&res, 0, sizeof(res));
                r.base.fail_every = periods[pi];
                fault_workload(&r, &m, &rng, 400, &res);
                finish_and_verify(&r, &m);
                model_free(&m);
                TF_CHECK(rig_teardown(&r) == 0);
            }
        }
    }
}

/* ---- overlay read failures ---------------------------------------------------------------- */

static void fault_overlay_read_errors(void)
{
    rig r;
    rig_params p;
    model m;
    tf_rng rng;
    uint8_t *buf;
    dmsfz_engine_stats s;
    uint64_t i;

    rig_params_default(&p);
    p.overlay_kind = RIG_OVL_MEMFILE;
    p.volume_size = 1u << 20;
    tf_set_context("overlay reads fail");
    TF_CHECK(rig_setup(&r, &p));
    TF_OK(rig_open_engine(&r));
    TF_CHECK(model_init(&m, &r));
    tf_rng_seed(&rng, tf_derive_seed(0xFE00));
    buf = (uint8_t *)malloc(8192);
    TF_CHECK(buf != NULL);
    tf_rng_fill(&rng, buf, 8192);
    TF_OK(dmsfz_engine_write(r.engine, 8192, buf, 8192));
    model_write(&m, 8192, buf, 8192);

    r.memfile.fail_all_reads = 1;
    TF_STATUS(DMSFZ_STATUS_OVERLAY_IO_ERROR, dmsfz_engine_read(r.engine, 8192, buf, 4096)); /* redirected */
    TF_OK(dmsfz_engine_read(r.engine, 0, buf, 4096));                                      /* baseline still fine */
    r.memfile.fail_all_reads = 0;
    TF_OK(dmsfz_engine_read(r.engine, 8192, buf, 4096));
    TF_CHECK(memcmp(buf, m.shadow + 8192, 4096) == 0);
    dmsfz_engine_get_stats(r.engine, &s);
    TF_EQ_U64(s.overlay_io_errors, 1);
    for (i = 0; i < 3; i++) { /* repeated failure does not wedge anything */
        r.memfile.fail_all_reads = 1;
        TF_STATUS(DMSFZ_STATUS_OVERLAY_IO_ERROR, dmsfz_engine_read(r.engine, 8192, buf, 4096));
        r.memfile.fail_all_reads = 0;
    }
    TF_CHECK(model_verify(&m, &r, 1));
    rig_check_base_untouched(&r);
    free(buf);
    model_free(&m);
    TF_CHECK(rig_teardown(&r) == 0);
}

/* ---- flush --------------------------------------------------------------------------------- */

static void fault_flush_error(void)
{
    rig r;
    rig_params p;
    dmsfz_engine_stats s;
    uint8_t blk[4096];

    rig_params_default(&p);
    p.overlay_kind = RIG_OVL_MEMFILE;
    p.volume_size = 1u << 20;
    tf_set_context("overlay flush fails");
    TF_CHECK(rig_setup(&r, &p));
    TF_OK(rig_open_engine(&r));
    memset(blk, 9, sizeof(blk));
    TF_OK(dmsfz_engine_write(r.engine, 0, blk, sizeof(blk)));

    r.memfile.fail_all_flushes = 1;
    TF_STATUS(DMSFZ_STATUS_OVERLAY_IO_ERROR, dmsfz_engine_flush(r.engine));
    TF_STATUS(DMSFZ_STATUS_OVERLAY_IO_ERROR, dmsfz_engine_flush(r.engine));
    r.memfile.fail_all_flushes = 0;
    TF_OK(dmsfz_engine_flush(r.engine)); /* recovers */
    dmsfz_engine_get_stats(r.engine, &s);
    TF_EQ_U64(s.flushes, 3);
    TF_EQ_U64(s.flush_errors, 2);
    /* A failed flush does not poison reads or writes. */
    TF_OK(dmsfz_engine_write(r.engine, 4096, blk, sizeof(blk)));
    TF_OK(dmsfz_engine_read(r.engine, 0, blk, sizeof(blk)));
    rig_check_base_untouched(&r);
    TF_CHECK(rig_teardown(&r) == 0);
}

/* ---- disk overlay creation ----------------------------------------------------------------- */

static void fault_disk_overlay_create(void)
{
    tp_env env;
    tp_memfile mf;
    dmsfz_disk_overlay_config cfg;
    dmsfz_overlay_backend be;
    dmsfz_disk_overlay_info info;

    tp_env_init(&env, 1, 0);
    TF_CHECK(tp_memfile_init(&mf, 0));
    memset(&cfg, 0, sizeof(cfg));
    cfg.file = tp_memfile_ops(&mf);
    cfg.capacity_bytes = 1u << 20;
    cfg.block_size = 4096;
    cfg.sector_size = 512;
    cfg.volume_size_bytes = 1u << 20;
    cfg.session_generation = 1;

    /* header write fails */
    tf_set_context("header write fails");
    mf.fail_all_writes = 1;
    TF_STATUS(DMSFZ_STATUS_OVERLAY_IO_ERROR, dmsfz_overlay_disk_create(&env.plat, &cfg, &be, &info));
    mf.fail_all_writes = 0;
    TF_CHECK(tp_env_check_clean(&env, "header write fails") == 0);

    /* torn header write */
    tf_set_context("torn header write");
    tp_memfile_tear_write_in(&mf, 1, 100, -1);
    TF_STATUS(DMSFZ_STATUS_OVERLAY_IO_ERROR, dmsfz_overlay_disk_create(&env.plat, &cfg, &be, &info));
    tp_memfile_clear_faults(&mf);
    TF_CHECK(tp_env_check_clean(&env, "torn header write") == 0);
    /* The torn header is just another stale header at the next boot. */
    cfg.session_generation = 2;
    TF_OK(dmsfz_overlay_disk_create(&env.plat, &cfg, &be, &info));
    TF_CHECK(info.previous_state == DMSFZ_OVL_PREV_BAD_CRC || info.previous_state == DMSFZ_OVL_PREV_BAD_MAGIC);
    be.destroy(be.context);

    /* header flush fails */
    tf_set_context("header flush fails");
    mf.fail_all_flushes = 1;
    TF_STATUS(DMSFZ_STATUS_OVERLAY_IO_ERROR, dmsfz_overlay_disk_create(&env.plat, &cfg, &be, &info));
    mf.fail_all_flushes = 0;
    TF_CHECK(tp_env_check_clean(&env, "header flush fails") == 0);

    /* parameter validation */
    tf_set_context("parameter validation");
    {
        dmsfz_disk_overlay_config bad = cfg;
        bad.file.get_size = NULL;
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_disk_create(&env.plat, &bad, &be, &info));
        bad = cfg;
        bad.file.write = NULL;
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_disk_create(&env.plat, &bad, &be, &info));
        bad = cfg;
        bad.block_size = 3000;
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_disk_create(&env.plat, &bad, &be, &info));
        bad = cfg;
        bad.sector_size = 100;
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_disk_create(&env.plat, &bad, &be, &info));
        bad = cfg;
        bad.capacity_bytes = 100;
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_disk_create(&env.plat, &bad, &be, &info));
        bad = cfg;
        bad.volume_size_bytes = 0;
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_disk_create(&env.plat, &bad, &be, &info));
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_disk_create(&env.plat, NULL, &be, &info));
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_disk_create(&env.plat, &cfg, NULL, &info));
    }
    {
        dmsfz_ram_overlay_config rc;
        rc.capacity_bytes = 0;
        rc.chunk_bytes = 0;
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_ram_create(&env.plat, &rc, &be));
        rc.capacity_bytes = 1u << 20;
        rc.chunk_bytes = 1000; /* not a power of two */
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_ram_create(&env.plat, &rc, &be));
        rc.chunk_bytes = 512; /* too small */
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_ram_create(&env.plat, &rc, &be));
    }
    TF_CHECK(tp_env_check_clean(&env, "parameter validation") == 0);
    tp_memfile_destroy(&mf);
}

void register_fault_tests(void)
{
    TF_REGISTER(fault_alloc_every_nth);
    TF_REGISTER(fault_alloc_at_every_position);
    TF_REGISTER(fault_create_every_allocation);
    TF_REGISTER(fault_overlay_write_errors);
    TF_REGISTER(fault_base_read_errors);
    TF_REGISTER(fault_overlay_read_errors);
    TF_REGISTER(fault_flush_error);
    TF_REGISTER(fault_disk_overlay_create);
}
