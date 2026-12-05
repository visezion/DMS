/* Test rig implementation.  See test_rig.h. */
#include "test_rig.h"

#include <stdlib.h>
#include <string.h>

static volatile LONG g_file_counter = 0;

void rig_params_default(rig_params *p)
{
    memset(p, 0, sizeof(*p));
    p->volume_size = 4u << 20;
    p->sector_size = 512;
    p->block_size = 4096;
    p->overlay_kind = RIG_OVL_RAM;
    p->base_kind = TP_BASE_MEM;
    p->base_seed = 0xBA5E1D0000000001ull;
    p->generation = 1;
    p->lock_check = 1;
    memcpy(p->volume_id, "DMSFZ-TEST-VOL-1", 16);
    memcpy(p->boot_id, "BOOT-ID-0000-001", 16);
}

static void rig_event_cb(void *context, const dmsfz_overlay_event *ev)
{
    rig *r = (rig *)context;
    LONG i = InterlockedIncrement(&r->nevents) - 1;

    if (i >= 0 && i < RIG_MAX_EVENTS) {
        r->events[i].old_level = ev->old_level;
        r->events[i].new_level = ev->new_level;
        r->events[i].used_bytes = ev->used_bytes;
    }
}

static void rig_latency_cb(void *context, dmsfz_op_kind op, uint64_t ns)
{
    rig *r = (rig *)context;
    (void)ns;
    if ((unsigned)op < 3u) {
        InterlockedIncrement(&r->latency_calls[op]);
    }
}

int rig_setup(rig *r, const rig_params *p)
{
    char name[64];
    char path[MAX_PATH];

    memset(r, 0, sizeof(*r));
    r->p = *p;
    tp_env_init(&r->env, p->lock_check, p->use_clock);
    r->memfile.data = NULL;
    r->winfile.h = INVALID_HANDLE_VALUE;

    snprintf(name, sizeof(name), "base-%ld-%u.img", (long)InterlockedIncrement(&g_file_counter),
             (unsigned)GetCurrentProcessId());
    if (!tp_base_init(&r->base, p->base_kind, p->volume_size, p->base_seed, name)) {
        return 0;
    }
    r->have_base = 1;
    if (p->base_kind != TP_BASE_SYNTH) {
        tp_base_hash(&r->base, r->base_hash);
        r->has_hash = 1;
    }

    if (p->overlay_kind == RIG_OVL_MEMFILE) {
        if (!tp_memfile_init(&r->memfile, 0)) {
            return 0;
        }
        r->have_medium = 1;
    } else if (p->overlay_kind == RIG_OVL_WINFILE) {
        snprintf(name, sizeof(name), "ovl-%ld-%u.bin", (long)InterlockedIncrement(&g_file_counter),
                 (unsigned)GetCurrentProcessId());
        tp_tmp_path(path, sizeof(path), name);
        if (!tp_winfile_open(&r->winfile, path, TP_FILE_CREATE)) {
            return 0;
        }
        r->have_medium = 1;
    }
    return 1;
}

dmsfz_status rig_open_engine(rig *r)
{
    dmsfz_overlay_backend backend;
    dmsfz_engine_config cfg;
    uint64_t overlay_max = r->p.overlay_max;
    dmsfz_status st;
    uint32_t block = r->p.block_size != 0 ? r->p.block_size : DMSFZ_DEFAULT_BLOCK_SIZE;

    memset(&backend, 0, sizeof(backend));
    if (overlay_max == 0) {
        overlay_max = ((r->p.volume_size + block - 1u) / block) * block;
    }

    if (r->p.overlay_kind == RIG_OVL_RAM) {
        dmsfz_ram_overlay_config rc;
        rc.capacity_bytes = overlay_max;
        rc.chunk_bytes = r->p.ram_chunk_bytes;
        st = dmsfz_overlay_ram_create(&r->env.plat, &rc, &backend);
    } else {
        dmsfz_disk_overlay_config dc;
        memset(&dc, 0, sizeof(dc));
        dc.file = r->p.overlay_kind == RIG_OVL_MEMFILE ? tp_memfile_ops(&r->memfile)
                                                       : tp_winfile_ops(&r->winfile);
        dc.capacity_bytes = overlay_max;
        dc.block_size = block;
        dc.sector_size = r->p.sector_size;
        dc.volume_size_bytes = r->p.volume_size;
        memcpy(dc.volume_id, r->p.volume_id, 16);
        dc.session_generation = r->p.generation;
        memcpy(dc.boot_id, r->p.boot_id, 16);
        st = dmsfz_overlay_disk_create(&r->env.plat, &dc, &backend, &r->disk_info);
    }
    if (st != DMSFZ_STATUS_OK) {
        return st;
    }

    dmsfz_engine_config_init(&cfg);
    cfg.flags = r->p.flags;
    cfg.platform = r->env.plat;
    cfg.base = tp_base_ops(&r->base);
    cfg.backend = backend;
    cfg.volume_size_bytes = r->p.volume_size;
    cfg.sector_size = r->p.sector_size;
    cfg.block_size = r->p.block_size;
    cfg.lock_stripes = r->p.stripes;
    cfg.overlay_max_bytes = overlay_max;
    cfg.warning_threshold_bytes = r->p.warn;
    cfg.critical_threshold_bytes = r->p.crit;
    if (r->p.events) {
        cfg.event_fn = rig_event_cb;
        cfg.event_context = r;
    }
    if (r->p.use_clock) {
        cfg.latency_fn = rig_latency_cb;
        cfg.latency_context = r;
    }
    r->nevents = 0;

    st = dmsfz_engine_create(&cfg, &r->engine);
    if (st != DMSFZ_STATUS_OK) {
        r->engine = NULL;
        backend.destroy(backend.context); /* ownership stays with us on failure */
        return st;
    }
    return DMSFZ_STATUS_OK;
}

void rig_close_engine(rig *r)
{
    if (r->engine != NULL) {
        dmsfz_engine_destroy(r->engine);
        r->engine = NULL;
    }
}

int rig_teardown(rig *r)
{
    int bad;

    rig_close_engine(r);
    if (r->p.overlay_kind == RIG_OVL_MEMFILE && r->memfile.data != NULL) {
        tp_memfile_destroy(&r->memfile);
    }
    if (r->p.overlay_kind == RIG_OVL_WINFILE) {
        tp_winfile_close(&r->winfile);
    }
    if (r->have_base) {
        tp_base_destroy(&r->base);
    }
    bad = tp_env_check_clean(&r->env, "rig");
    return bad;
}

void rig_check_base_untouched(rig *r)
{
    uint8_t now[32];

    if (!r->has_hash) {
        return;
    }
    tp_base_hash(&r->base, now);
    TF_CHECK_MSG(memcmp(now, r->base_hash, 32) == 0, "BASELINE WAS MODIFIED (hash mismatch)");
}

void rig_base_bytes(const rig *r, uint64_t offset, void *buf, size_t len)
{
    tp_pattern(r->p.base_seed, offset, buf, len);
}

int rig_compare(rig *r, const uint8_t *expected, uint64_t offset, size_t len)
{
    uint8_t *buf;
    size_t done = 0;
    tf_rng rng;
    uint32_t sector = r->p.sector_size;

    buf = (uint8_t *)malloc(len > 0 ? len : 1u);
    if (buf == NULL) {
        printf("    rig_compare: out of memory\n");
        return 0;
    }
    tf_rng_seed(&rng, offset ^ (uint64_t)len ^ 0x5151ull);
    while (done < len) {
        /* Odd piece sizes (multiples of the sector size) so that request splitting
         * differs from the writes that produced the data. */
        size_t piece = (size_t)(tf_rng_range(&rng, 1, 700) * sector);
        dmsfz_status st;

        if (piece > len - done) {
            piece = len - done;
        }
        st = dmsfz_engine_read(r->engine, offset + done, buf + done, piece);
        if (st != DMSFZ_STATUS_OK) {
            printf("    rig_compare: read at %llu len %zu failed: %s\n",
                   (unsigned long long)(offset + done), piece, dmsfz_status_string(st));
            free(buf);
            return 0;
        }
        done += piece;
    }
    if (len > 0 && memcmp(buf, expected, len) != 0) {
        size_t i = 0;
        while (buf[i] == expected[i]) {
            i++;
        }
        printf("    rig_compare: MISMATCH at volume offset %llu (got 0x%02x, expected 0x%02x)\n",
               (unsigned long long)(offset + i), buf[i], expected[i]);
        free(buf);
        return 0;
    }
    free(buf);
    return 1;
}

uint64_t rig_count_redirected(rig *r)
{
    uint64_t count = 0;
    uint64_t off;
    uint32_t block = r->p.block_size != 0 ? r->p.block_size : DMSFZ_DEFAULT_BLOCK_SIZE;

    for (off = 0; off < r->p.volume_size; off += block) {
        if (dmsfz_engine_is_redirected(r->engine, off)) {
            count++;
        }
    }
    return count;
}
