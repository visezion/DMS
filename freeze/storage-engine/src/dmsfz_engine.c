/*
 * DMS Freeze storage engine core: copy-on-write overlay over a read-only base.
 *
 * Reading guide (the design document has the long version):
 *
 *   Request -> split into "chunks" of at most `stripe_count` consecutive blocks.
 *   A chunk takes the stripe locks of its blocks in ascending stripe order
 *   (shared for reads, exclusive for writes and discards), so the lock order is
 *   total and a chunk is atomic with respect to every other request that
 *   touches any of the same blocks.  No thread ever waits for a stripe lock
 *   while holding a higher-numbered one.
 *
 *   Lock order (outermost first):   stripe[0..N-1] ascending
 *                                 -> alloc lock (short, never held across I/O)
 *                                 -> (nothing)
 *   The notify lock is only ever taken with no other engine lock held.
 *
 *   A write chunk does all of its fallible work BEFORE modifying any overlay
 *   data: map nodes, scratch buffers, slot reservation and the base reads for
 *   read-modify-write.  Only then does it write overlay data, and a block's
 *   mapping is published strictly after the data write that makes the slot
 *   valid has succeeded.
 *
 *   There is no code in this file (or anywhere in the library) that writes the
 *   base device: dmsfz_base_ops has no write callback.
 */
#include "dmsfz_engine.h"

#include "dmsfz_blockmap.h"
#include "dmsfz_internal.h"
#include "dmsfz_slots.h"

#define CHUNK_MAX DMSFZ_MAX_LOCK_STRIPES

struct dmsfz_engine {
    dmsfz_platform plat;
    dmsfz_base_ops base;
    dmsfz_overlay_backend backend;

    uint64_t volume_size;
    uint64_t nblocks;
    uint32_t sector_size;
    uint32_t block_size;
    uint32_t block_shift;
    uint32_t flags;

    uint32_t stripe_count;
    uint32_t stripe_mask;
    void *stripes[DMSFZ_MAX_LOCK_STRIPES];

    dmsfz_blockmap map;
    dmsfz_slotmap slots;
    void *alloc_lock;   /* protects `slots` and `level` updates */
    void *notify_lock;  /* serialises event delivery; protects last_notified */

    uint64_t max_blocks;
    uint64_t max_bytes;
    uint64_t warning_bytes;
    uint64_t critical_bytes;

    volatile uint32_t level;   /* dmsfz_overlay_level, updated under alloc_lock */
    uint32_t last_notified;    /* protected by notify_lock */

    dmsfz_overlay_event_fn event_fn;
    void *event_context;
    dmsfz_latency_fn latency_fn;
    void *latency_context;

    dmsfz_engine_stats stats;
};

/* ------------------------------------------------------------------------ */
/* Small helpers                                                             */
/* ------------------------------------------------------------------------ */

/*
 * Statistics are lock-free shared counters.  They cost a few locked adds on shared cache lines per
 * request, which limits multi-thread scaling for SMALL requests (measured, see the design document);
 * a kernel port should shard them per processor.  Building with -DDMSFZ_NO_STATS compiles the updates
 * out (the counters then stay 0) so that the cost can be measured.
 */
static inline void stat_add(volatile uint64_t *counter, uint64_t value)
{
#ifdef DMSFZ_NO_STATS
    (void)counter;
    (void)value;
#else
    if (value != 0) {
        (void)dmsfz_add64(counter, value);
    }
#endif
}

static inline uint64_t block_start(const dmsfz_engine *e, uint64_t block)
{
    return block << e->block_shift;
}

/* Bytes of block `block` that lie inside the volume (the last block may be short). */
static inline uint32_t block_valid_len(const dmsfz_engine *e, uint64_t block)
{
    uint64_t remaining = e->volume_size - block_start(e, block);
    return remaining < e->block_size ? (uint32_t)remaining : e->block_size;
}

static dmsfz_status check_range(const dmsfz_engine *e, uint64_t offset, uint64_t length)
{
    if (((offset | length) & (uint64_t)(e->sector_size - 1u)) != 0) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    if (offset > e->volume_size || length > e->volume_size - offset) {
        return DMSFZ_STATUS_OUT_OF_RANGE;
    }
    return DMSFZ_STATUS_OK;
}

static dmsfz_status normalize_base_status(dmsfz_status st)
{
    return st == DMSFZ_STATUS_INSUFFICIENT_RESOURCES ? st : DMSFZ_STATUS_BASE_IO_ERROR;
}

static dmsfz_status normalize_overlay_status(dmsfz_status st, int allow_full)
{
    if (st == DMSFZ_STATUS_INSUFFICIENT_RESOURCES) {
        return st;
    }
    if (st == DMSFZ_STATUS_OVERLAY_FULL && allow_full) {
        return st;
    }
    return DMSFZ_STATUS_OVERLAY_IO_ERROR;
}

static void count_error(dmsfz_engine *e, dmsfz_status st)
{
    switch (st) {
    case DMSFZ_STATUS_INVALID_PARAMETER:
    case DMSFZ_STATUS_OUT_OF_RANGE:
        stat_add(&e->stats.rejected_invalid, 1);
        break;
    case DMSFZ_STATUS_OVERLAY_FULL:
        stat_add(&e->stats.rejected_full, 1);
        break;
    case DMSFZ_STATUS_BASE_IO_ERROR:
        stat_add(&e->stats.base_read_errors, 1);
        break;
    case DMSFZ_STATUS_OVERLAY_IO_ERROR:
        stat_add(&e->stats.overlay_io_errors, 1);
        break;
    case DMSFZ_STATUS_INSUFFICIENT_RESOURCES:
        stat_add(&e->stats.nomem_errors, 1);
        break;
    default:
        break;
    }
}

/* ------------------------------------------------------------------------ */
/* Stripe locks                                                              */
/* ------------------------------------------------------------------------ */

/*
 * Locks `count` (<= stripe_count) consecutive blocks starting at `first_block`.
 * Consecutive blocks map to consecutive stripes modulo stripe_count, so the set
 * is a cyclic range; acquiring [0, wrap) before [start, N) keeps the global
 * order strictly ascending.
 */
static void lock_blocks(dmsfz_engine *e, uint64_t first_block, uint32_t count, int exclusive)
{
    uint32_t start = (uint32_t)(first_block & e->stripe_mask);
    uint32_t i;

    if (start + count <= e->stripe_count) {
        for (i = start; i < start + count; i++) {
            if (exclusive) {
                dmsfz_lock_exclusive(&e->plat, e->stripes[i]);
            } else {
                dmsfz_lock_shared(&e->plat, e->stripes[i]);
            }
        }
    } else {
        uint32_t wrap = start + count - e->stripe_count;
        for (i = 0; i < wrap; i++) {
            if (exclusive) {
                dmsfz_lock_exclusive(&e->plat, e->stripes[i]);
            } else {
                dmsfz_lock_shared(&e->plat, e->stripes[i]);
            }
        }
        for (i = start; i < e->stripe_count; i++) {
            if (exclusive) {
                dmsfz_lock_exclusive(&e->plat, e->stripes[i]);
            } else {
                dmsfz_lock_shared(&e->plat, e->stripes[i]);
            }
        }
    }
}

static void unlock_blocks(dmsfz_engine *e, uint64_t first_block, uint32_t count, int exclusive)
{
    uint32_t start = (uint32_t)(first_block & e->stripe_mask);
    uint32_t i;

    if (start + count <= e->stripe_count) {
        for (i = start + count; i > start; i--) {
            if (exclusive) {
                dmsfz_unlock_exclusive(&e->plat, e->stripes[i - 1u]);
            } else {
                dmsfz_unlock_shared(&e->plat, e->stripes[i - 1u]);
            }
        }
    } else {
        uint32_t wrap = start + count - e->stripe_count;
        for (i = e->stripe_count; i > start; i--) {
            if (exclusive) {
                dmsfz_unlock_exclusive(&e->plat, e->stripes[i - 1u]);
            } else {
                dmsfz_unlock_shared(&e->plat, e->stripes[i - 1u]);
            }
        }
        for (i = wrap; i > 0; i--) {
            if (exclusive) {
                dmsfz_unlock_exclusive(&e->plat, e->stripes[i - 1u]);
            } else {
                dmsfz_unlock_shared(&e->plat, e->stripes[i - 1u]);
            }
        }
    }
}

/* ------------------------------------------------------------------------ */
/* Usage level and events                                                    */
/* ------------------------------------------------------------------------ */

/* Caller holds alloc_lock. */
static uint32_t compute_level_locked(const dmsfz_engine *e)
{
    uint64_t used_bytes;

    /* Exhausted means "a new block cannot be allocated".  If the overlay can
     * hold every block of the volume it can never run out. */
    if ((uint64_t)e->slots.limit < e->nblocks && e->slots.used >= e->slots.limit) {
        return DMSFZ_LEVEL_EXHAUSTED;
    }
    used_bytes = (uint64_t)e->slots.used * e->block_size;
    if (used_bytes >= e->critical_bytes) {
        return DMSFZ_LEVEL_CRITICAL;
    }
    if (used_bytes >= e->warning_bytes) {
        return DMSFZ_LEVEL_WARNING;
    }
    return DMSFZ_LEVEL_NORMAL;
}

static void update_level_locked(dmsfz_engine *e)
{
    dmsfz_store32(&e->level, compute_level_locked(e));
}

/*
 * Delivers pending level changes, one step at a time and in order.  Called
 * with no other engine lock held.  The delivery lock serialises callbacks, and
 * because each deliverer re-reads the current level under it, a change made by
 * any thread is delivered exactly once, even if another thread's callback is
 * still running.  Changes that cancel out before delivery are not reported.
 */
static void deliver_events(dmsfz_engine *e)
{
    if (e->event_fn == NULL) {
        return;
    }
    dmsfz_lock_exclusive(&e->plat, e->notify_lock);
    for (;;) {
        uint32_t cur = dmsfz_load32(&e->level);
        uint32_t last = e->last_notified;
        dmsfz_overlay_event ev;

        if (cur == last) {
            break;
        }
        ev.old_level = last;
        ev.new_level = cur > last ? last + 1u : last - 1u;
        ev.used_bytes = (uint64_t)dmsfz_load32(&e->slots.used) * e->block_size;
        ev.max_bytes = e->max_bytes;
        e->last_notified = ev.new_level;
        e->event_fn(e->event_context, &ev);
    }
    dmsfz_unlock_exclusive(&e->plat, e->notify_lock);
}

/* ------------------------------------------------------------------------ */
/* Slot reservation                                                          */
/* ------------------------------------------------------------------------ */

/* All-or-nothing reservation of `n` slots. */
static dmsfz_status reserve_slots(dmsfz_engine *e, uint32_t n, uint32_t *out)
{
    dmsfz_status st = DMSFZ_STATUS_OK;
    uint32_t got = 0;

    dmsfz_lock_exclusive(&e->plat, e->alloc_lock);
    if (dmsfz_slots_available(&e->slots) < n) {
        st = DMSFZ_STATUS_OVERLAY_FULL;
    } else {
        while (got < n) {
            st = dmsfz_slots_alloc(&e->slots, &out[got]);
            if (st != DMSFZ_STATUS_OK) {
                break;
            }
            got++;
        }
        if (st != DMSFZ_STATUS_OK) {
            while (got > 0) {
                got--;
                (void)dmsfz_slots_free(&e->slots, out[got]);
            }
        }
    }
    update_level_locked(e);
    dmsfz_unlock_exclusive(&e->plat, e->alloc_lock);
    return st;
}

static void release_slots(dmsfz_engine *e, const uint32_t *slots, uint32_t n)
{
    uint32_t i;

    if (n == 0) {
        return;
    }
    dmsfz_lock_exclusive(&e->plat, e->alloc_lock);
    for (i = 0; i < n; i++) {
        (void)dmsfz_slots_free(&e->slots, slots[i]);
    }
    update_level_locked(e);
    dmsfz_unlock_exclusive(&e->plat, e->alloc_lock);
}

/* The backing store reported it is physically full at `slot`: treat that point
 * as the capacity of the overlay from now on. */
static void lower_horizon(dmsfz_engine *e, uint32_t slot)
{
    dmsfz_lock_exclusive(&e->plat, e->alloc_lock);
    dmsfz_slots_lower_limit(&e->slots, slot);
    update_level_locked(e);
    dmsfz_unlock_exclusive(&e->plat, e->alloc_lock);
}

/* ------------------------------------------------------------------------ */
/* Latency                                                                   */
/* ------------------------------------------------------------------------ */

static uint64_t latency_begin(const dmsfz_engine *e)
{
    return e->plat.now_ns != NULL ? e->plat.now_ns(e->plat.context) : 0;
}

static void latency_end(dmsfz_engine *e, dmsfz_op_kind op, dmsfz_latency_stats *ls, uint64_t t0)
{
    uint64_t t1;
    uint64_t dt;
    unsigned bucket;

    if (e->plat.now_ns == NULL) {
        return;
    }
    t1 = e->plat.now_ns(e->plat.context);
    dt = t1 >= t0 ? t1 - t0 : 0;
    bucket = dt == 0 ? 0u : dmsfz_log2_64(dt);
    if (bucket >= DMSFZ_LATENCY_BUCKETS) {
        bucket = DMSFZ_LATENCY_BUCKETS - 1u;
    }
    (void)dmsfz_add64(&ls->count, 1u);
    (void)dmsfz_add64(&ls->total_ns, dt);
    dmsfz_max64(&ls->max_ns, dt);
    (void)dmsfz_add64(&ls->buckets[bucket], 1u);
    if (e->latency_fn != NULL) {
        e->latency_fn(e->latency_context, op, dt);
    }
}

/* ------------------------------------------------------------------------ */
/* Read path                                                                 */
/* ------------------------------------------------------------------------ */

typedef struct read_acc {
    uint64_t blocks_overlay;
    uint64_t blocks_base;
    uint64_t base_ops;
    uint64_t overlay_ops;
} read_acc;

typedef struct read_run {
    int kind;       /* 0 none, 1 base, 2 overlay */
    uint64_t pos;   /* volume offset (base) or overlay offset (overlay) */
    size_t len;
    uint8_t *dst;
} read_run;

static dmsfz_status read_run_flush(dmsfz_engine *e, read_run *run, read_acc *acc)
{
    dmsfz_status st = DMSFZ_STATUS_OK;

    if (run->kind == 1) {
        acc->base_ops++;
        st = e->base.read(e->base.context, run->pos, run->dst, run->len);
        if (st != DMSFZ_STATUS_OK) {
            st = normalize_base_status(st);
        }
    } else if (run->kind == 2) {
        acc->overlay_ops++;
        st = e->backend.read(e->backend.context, run->pos, run->dst, run->len);
        if (st != DMSFZ_STATUS_OK) {
            st = normalize_overlay_status(st, 0);
        }
    }
    run->kind = 0;
    run->len = 0;
    return st;
}

/* [pos, pos+len) spans at most stripe_count blocks. */
static dmsfz_status read_chunk(dmsfz_engine *e, uint64_t pos, uint8_t *dst, size_t len, read_acc *acc)
{
    const uint64_t end = pos + len;
    const uint64_t first_block = pos >> e->block_shift;
    const uint64_t last_block = (end - 1u) >> e->block_shift;
    const uint32_t nb = (uint32_t)(last_block - first_block + 1u);
    const uint64_t block_mask = (uint64_t)e->block_size - 1u;
    read_run run;
    uint32_t *leaf = NULL;
    uint64_t leaf_index = UINT64_MAX;
    dmsfz_status st = DMSFZ_STATUS_OK;

    run.kind = 0;
    run.pos = 0;
    run.len = 0;
    run.dst = dst;

    lock_blocks(e, first_block, nb, 0);

    while (pos < end) {
        uint64_t b = pos >> e->block_shift;
        uint64_t in_block = pos & block_mask;
        uint64_t room = (uint64_t)e->block_size - in_block;
        size_t seg = (size_t)dmsfz_min_u64(end - pos, room);
        uint32_t slot = DMSFZ_SLOT_NONE;

        if ((b >> DMSFZ_BM_LEAF_BITS) != leaf_index) {
            st = dmsfz_bm_get_leaf(&e->map, b, 0, &leaf, NULL);
            if (st != DMSFZ_STATUS_OK) {
                break;
            }
            leaf_index = b >> DMSFZ_BM_LEAF_BITS;
        }
        if (leaf != NULL) {
            slot = leaf[b & (DMSFZ_BM_LEAF_ENTRIES - 1u)];
        }

        if (slot == DMSFZ_SLOT_NONE) {
            acc->blocks_base++;
            if (run.kind == 1) {
                run.len += seg;
            } else {
                st = read_run_flush(e, &run, acc);
                if (st != DMSFZ_STATUS_OK) {
                    break;
                }
                run.kind = 1;
                run.pos = pos;
                run.len = seg;
                run.dst = dst;
            }
        } else {
            uint64_t ovl = (uint64_t)slot * e->block_size + in_block;

            acc->blocks_overlay++;
            if (run.kind == 2 && run.pos + run.len == ovl) {
                run.len += seg;
            } else {
                st = read_run_flush(e, &run, acc);
                if (st != DMSFZ_STATUS_OK) {
                    break;
                }
                run.kind = 2;
                run.pos = ovl;
                run.len = seg;
                run.dst = dst;
            }
        }
        pos += seg;
        dst += seg;
    }
    if (st == DMSFZ_STATUS_OK) {
        st = read_run_flush(e, &run, acc);
    }

    unlock_blocks(e, first_block, nb, 0);
    return st;
}

static dmsfz_status read_impl(dmsfz_engine *e, uint64_t offset, void *buffer, size_t length)
{
    read_acc acc;
    uint8_t *dst = (uint8_t *)buffer;
    uint64_t pos = offset;
    size_t remaining = length;
    dmsfz_status st;

    st = check_range(e, offset, (uint64_t)length);
    if (st != DMSFZ_STATUS_OK) {
        count_error(e, st);
        return st;
    }
    if (length == 0) {
        return DMSFZ_STATUS_OK;
    }
    if (buffer == NULL) {
        count_error(e, DMSFZ_STATUS_INVALID_PARAMETER);
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    memset(&acc, 0, sizeof(acc));
    while (remaining > 0) {
        uint64_t first_block = pos >> e->block_shift;
        uint64_t window_end = (first_block + e->stripe_count) << e->block_shift;
        size_t n = (size_t)dmsfz_min_u64((uint64_t)remaining, window_end - pos);

        st = read_chunk(e, pos, dst, n, &acc);
        if (st != DMSFZ_STATUS_OK) {
            break;
        }
        pos += n;
        dst += n;
        remaining -= n;
    }

    stat_add(&e->stats.base_read_ops, acc.base_ops);
    stat_add(&e->stats.overlay_read_ops, acc.overlay_ops);
    stat_add(&e->stats.read_blocks_base, acc.blocks_base);
    stat_add(&e->stats.read_blocks_overlay, acc.blocks_overlay);
    if (st == DMSFZ_STATUS_OK) {
        stat_add(&e->stats.reads, 1);
        stat_add(&e->stats.read_bytes, (uint64_t)length);
    } else {
        count_error(e, st);
    }
    return st;
}

/* ------------------------------------------------------------------------ */
/* Write path                                                                */
/* ------------------------------------------------------------------------ */

typedef struct write_acc {
    uint64_t blocks_allocated;
    uint64_t blocks_rewritten;
    uint64_t rmw_ops;
    uint64_t cow_copies;
    uint64_t overlay_write_ops;
    uint64_t base_ops;
} write_acc;

typedef struct write_plan {
    uint32_t *entry;      /* leaf entry of this block (protected by its stripe) */
    uint32_t slot;        /* existing slot, or the reserved one for a new block */
    uint32_t cov_start;   /* offset inside the block where request data starts */
    uint32_t cov_len;     /* request bytes inside this block */
    uint32_t vlen;        /* bytes of this block that lie inside the volume */
    uint8_t is_new;       /* block was unmapped when the chunk started */
    uint8_t rmw;          /* new block that is only partially covered */
    uint8_t published;
    uint8_t scratch_idx;
} write_plan;

typedef struct write_run {
    int active;
    uint64_t off;         /* overlay offset */
    const uint8_t *ptr;   /* source data */
    size_t len;
    uint32_t first;       /* plan index range covered by this run */
    uint32_t last;
} write_run;

/* Writes one coalesced run and, on success, publishes the new blocks in it. */
static dmsfz_status write_run_flush(dmsfz_engine *e, write_plan *plan, write_run *run, write_acc *acc)
{
    dmsfz_status st;
    uint32_t i;

    if (!run->active) {
        return DMSFZ_STATUS_OK;
    }
    run->active = 0;

    acc->overlay_write_ops++;
    st = e->backend.write(e->backend.context, run->off, run->ptr, run->len);
    if (st != DMSFZ_STATUS_OK) {
        st = normalize_overlay_status(st, 1);
        if (st == DMSFZ_STATUS_OVERLAY_FULL) {
            /* Physical exhaustion: the lowest new slot of this run is where the
             * store ran out. */
            uint32_t lowest = DMSFZ_SLOT_NONE;
            for (i = run->first; i <= run->last; i++) {
                if (plan[i].is_new && plan[i].slot < lowest) {
                    lowest = plan[i].slot;
                }
            }
            if (lowest != DMSFZ_SLOT_NONE) {
                lower_horizon(e, lowest);
            }
        }
        return st;
    }

    /* The data is in the slots: only now make it visible. */
    for (i = run->first; i <= run->last; i++) {
        if (plan[i].is_new) {
            *plan[i].entry = plan[i].slot;
            plan[i].published = 1;
            acc->blocks_allocated++;
        } else {
            acc->blocks_rewritten++;
        }
    }
    return DMSFZ_STATUS_OK;
}

/* [pos, pos+len) spans at most stripe_count blocks. */
static dmsfz_status write_chunk(dmsfz_engine *e, uint64_t pos, const uint8_t *src, size_t len,
                                write_acc *acc)
{
    write_plan plan[CHUNK_MAX];
    uint32_t new_slots[CHUNK_MAX];
    uint8_t *scratch[2] = { NULL, NULL };
    const uint64_t end = pos + len;
    const uint64_t first_block = pos >> e->block_shift;
    const uint64_t last_block = (end - 1u) >> e->block_shift;
    const uint32_t nb = (uint32_t)(last_block - first_block + 1u);
    uint32_t need_new = 0;
    uint32_t nscratch = 0;
    uint32_t reserved = 0;
    uint32_t i;
    uint32_t *leaf = NULL;
    uint64_t leaf_index = UINT64_MAX;
    write_run run;
    dmsfz_status st = DMSFZ_STATUS_OK;

    memset(&run, 0, sizeof(run));
    lock_blocks(e, first_block, nb, 1);

    /* ---- Pass 1: locate (and if needed create) every map entry ---------- */
    for (i = 0; i < nb; i++) {
        uint64_t b = first_block + i;
        uint64_t bs = block_start(e, b);
        uint32_t vl = block_valid_len(e, b);
        uint64_t c0 = pos > bs ? pos : bs;
        uint64_t c1 = end < bs + vl ? end : bs + vl;
        write_plan *p = &plan[i];

        if ((b >> DMSFZ_BM_LEAF_BITS) != leaf_index) {
            st = dmsfz_bm_get_leaf(&e->map, b, 1, &leaf, NULL);
            if (st != DMSFZ_STATUS_OK) {
                goto out;
            }
            leaf_index = b >> DMSFZ_BM_LEAF_BITS;
        }
        p->entry = &leaf[b & (DMSFZ_BM_LEAF_ENTRIES - 1u)];
        p->cov_start = (uint32_t)(c0 - bs);
        p->cov_len = (uint32_t)(c1 - c0);
        p->vlen = vl;
        p->published = 0;
        p->rmw = 0;
        p->scratch_idx = 0;
        if (*p->entry != DMSFZ_SLOT_NONE) {
            p->is_new = 0;
            p->slot = *p->entry;
        } else {
            p->is_new = 1;
            p->slot = DMSFZ_SLOT_NONE;
            need_new++;
            if (!(p->cov_start == 0 && p->cov_len == vl)) {
                p->rmw = 1;
                if (nscratch >= 2u) { /* impossible: only the first/last block can be partial */
                    st = DMSFZ_STATUS_INVALID_PARAMETER;
                    goto out;
                }
                p->scratch_idx = (uint8_t)nscratch++;
            }
        }
    }

    /* ---- Scratch images for read-modify-write of new blocks ------------- */
    for (i = 0; i < nscratch; i++) {
        scratch[i] = (uint8_t *)dmsfz_mem_alloc(&e->plat, e->block_size, DMSFZ_TAG_SCRATCH);
        if (scratch[i] == NULL) {
            st = DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
            goto out;
        }
    }

    /* ---- Reserve every slot this chunk needs, all or nothing ------------ */
    if (need_new > 0) {
        uint32_t j = 0;

        st = reserve_slots(e, need_new, new_slots);
        if (st != DMSFZ_STATUS_OK) {
            goto out;
        }
        reserved = need_new;
        for (i = 0; i < nb; i++) {
            if (plan[i].is_new) {
                plan[i].slot = new_slots[j++];
            }
        }
    }

    /* ---- Build the merged images (base reads happen before any write) --- */
    for (i = 0; i < nb; i++) {
        write_plan *p = &plan[i];
        uint64_t bs = block_start(e, first_block + i);
        int partial = !(p->cov_start == 0 && p->cov_len == p->vlen);

        if (partial) {
            acc->rmw_ops++;
        }
        if (p->rmw) {
            uint8_t *img = scratch[p->scratch_idx];
            uint32_t head = p->cov_start;
            uint32_t tail_off = p->cov_start + p->cov_len;
            uint32_t tail = p->vlen - tail_off;

            if (head > 0) {
                acc->base_ops++;
                st = e->base.read(e->base.context, bs, img, head);
                if (st != DMSFZ_STATUS_OK) {
                    st = normalize_base_status(st);
                    goto out;
                }
            }
            if (tail > 0) {
                acc->base_ops++;
                st = e->base.read(e->base.context, bs + tail_off, img + tail_off, tail);
                if (st != DMSFZ_STATUS_OK) {
                    st = normalize_base_status(st);
                    goto out;
                }
            }
            memcpy(img + head, src + ((bs + head) - pos), p->cov_len);
            acc->cow_copies++;
        }
    }

    /* ---- Write overlay data; publish each mapping only after its data ---- */
    for (i = 0; i < nb; i++) {
        write_plan *p = &plan[i];
        uint64_t bs = block_start(e, first_block + i);

        if (p->rmw) {
            st = write_run_flush(e, plan, &run, acc);
            if (st != DMSFZ_STATUS_OK) {
                goto out;
            }
            run.active = 1;
            run.off = (uint64_t)p->slot * e->block_size;
            run.ptr = scratch[p->scratch_idx];
            run.len = p->vlen;
            run.first = i;
            run.last = i;
            st = write_run_flush(e, plan, &run, acc);
            if (st != DMSFZ_STATUS_OK) {
                goto out;
            }
        } else {
            uint64_t off = (uint64_t)p->slot * e->block_size + p->cov_start;
            const uint8_t *ptr = src + ((bs + p->cov_start) - pos);

            if (run.active && run.off + run.len == off && run.ptr + run.len == ptr) {
                run.len += p->cov_len;
                run.last = i;
            } else {
                st = write_run_flush(e, plan, &run, acc);
                if (st != DMSFZ_STATUS_OK) {
                    goto out;
                }
                run.active = 1;
                run.off = off;
                run.ptr = ptr;
                run.len = p->cov_len;
                run.first = i;
                run.last = i;
            }
        }
    }
    st = write_run_flush(e, plan, &run, acc);

out:
    /* Give back every reserved slot that never got published. */
    if (reserved > 0) {
        uint32_t n = 0;
        for (i = 0; i < nb; i++) {
            if (plan[i].is_new && !plan[i].published) {
                new_slots[n++] = plan[i].slot;
            }
        }
        release_slots(e, new_slots, n);
    }
    unlock_blocks(e, first_block, nb, 1);
    dmsfz_mem_free(&e->plat, scratch[0], e->block_size, DMSFZ_TAG_SCRATCH);
    dmsfz_mem_free(&e->plat, scratch[1], e->block_size, DMSFZ_TAG_SCRATCH);
    return st;
}

static dmsfz_status write_impl(dmsfz_engine *e, uint64_t offset, const void *buffer, size_t length)
{
    write_acc acc;
    const uint8_t *src = (const uint8_t *)buffer;
    uint64_t pos = offset;
    size_t remaining = length;
    dmsfz_status st;

    st = check_range(e, offset, (uint64_t)length);
    if (st != DMSFZ_STATUS_OK) {
        count_error(e, st);
        return st;
    }
    if (length == 0) {
        return DMSFZ_STATUS_OK;
    }
    if (buffer == NULL) {
        count_error(e, DMSFZ_STATUS_INVALID_PARAMETER);
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    /* EXHAUSTED: the volume behaves as write protected.  Refusing here, before
     * any other work, is what guarantees that a full overlay can only ever
     * produce an error, never a write somewhere else. */
    if (dmsfz_load32(&e->level) == DMSFZ_LEVEL_EXHAUSTED) {
        count_error(e, DMSFZ_STATUS_OVERLAY_FULL);
        return DMSFZ_STATUS_OVERLAY_FULL;
    }

    memset(&acc, 0, sizeof(acc));
    while (remaining > 0) {
        uint64_t first_block = pos >> e->block_shift;
        uint64_t window_end = (first_block + e->stripe_count) << e->block_shift;
        size_t n = (size_t)dmsfz_min_u64((uint64_t)remaining, window_end - pos);

        st = write_chunk(e, pos, src, n, &acc);
        deliver_events(e);
        if (st != DMSFZ_STATUS_OK) {
            break;
        }
        pos += n;
        src += n;
        remaining -= n;
    }

    stat_add(&e->stats.blocks_allocated, acc.blocks_allocated);
    stat_add(&e->stats.blocks_rewritten, acc.blocks_rewritten);
    stat_add(&e->stats.rmw_ops, acc.rmw_ops);
    stat_add(&e->stats.cow_copies, acc.cow_copies);
    stat_add(&e->stats.overlay_write_ops, acc.overlay_write_ops);
    stat_add(&e->stats.base_read_ops, acc.base_ops);
    if (st == DMSFZ_STATUS_OK) {
        stat_add(&e->stats.writes, 1);
        stat_add(&e->stats.write_bytes, (uint64_t)length);
    } else {
        count_error(e, st);
    }
    return st;
}

/* ------------------------------------------------------------------------ */
/* Discard                                                                   */
/* ------------------------------------------------------------------------ */

static dmsfz_status discard_impl(dmsfz_engine *e, uint64_t offset, uint64_t length)
{
    uint64_t end;
    uint64_t first;
    uint64_t last_excl;
    uint64_t b;
    uint64_t dropped_total = 0;
    dmsfz_status st;

    st = check_range(e, offset, length);
    if (st != DMSFZ_STATUS_OK) {
        count_error(e, st);
        return st;
    }
    if (length == 0) {
        return DMSFZ_STATUS_OK;
    }
    stat_add(&e->stats.discards, 1);
    stat_add(&e->stats.discard_bytes, length);
    if ((e->flags & DMSFZ_ENGINE_FLAG_DISCARD_NOOP) != 0) {
        return DMSFZ_STATUS_OK;
    }

    /* Only blocks the range covers completely can be dropped; partially covered
     * blocks at either end keep their data.  A short final block counts as fully
     * covered when the range reaches the end of the volume. */
    end = offset + length;
    first = (offset + e->block_size - 1u) >> e->block_shift;
    last_excl = end >> e->block_shift;
    if (end == e->volume_size && last_excl < e->nblocks) {
        last_excl = e->nblocks;
    }

    b = first;
    while (b < last_excl) {
        uint32_t *leaf = NULL;
        uint64_t skip = b + 1u;
        uint64_t stop;
        uint32_t nb;
        uint32_t freed = 0;
        uint32_t freed_slots[CHUNK_MAX];
        uint64_t k;

        st = dmsfz_bm_get_leaf(&e->map, b, 0, &leaf, &skip);
        if (st != DMSFZ_STATUS_OK) {
            return st; /* cannot happen: b < nblocks */
        }
        if (leaf == NULL) {
            b = skip > b ? skip : b + 1u; /* jump over a missing subtree */
            continue;
        }

        /* Stay inside this leaf and inside one lock window. */
        stop = (b | (DMSFZ_BM_LEAF_ENTRIES - 1u)) + 1u;
        stop = dmsfz_min_u64(stop, last_excl);
        stop = dmsfz_min_u64(stop, b + e->stripe_count);
        nb = (uint32_t)(stop - b);

        lock_blocks(e, b, nb, 1);
        for (k = b; k < stop; k++) {
            uint32_t v = leaf[k & (DMSFZ_BM_LEAF_ENTRIES - 1u)];
            if (v != DMSFZ_SLOT_NONE) {
                leaf[k & (DMSFZ_BM_LEAF_ENTRIES - 1u)] = DMSFZ_SLOT_NONE;
                freed_slots[freed++] = v;
            }
        }
        /* No reader can still be using these slots: every reader of a block
         * holds that block's stripe lock shared, and we hold it exclusive. */
        release_slots(e, freed_slots, freed);
        unlock_blocks(e, b, nb, 1);

        dropped_total += freed;
        if (freed > 0) {
            deliver_events(e);
        }
        b = stop;
    }

    stat_add(&e->stats.blocks_discarded, dropped_total);
    return DMSFZ_STATUS_OK;
}

/* ------------------------------------------------------------------------ */
/* Public API                                                                */
/* ------------------------------------------------------------------------ */

void dmsfz_engine_config_init(dmsfz_engine_config *config)
{
    memset(config, 0, sizeof(*config));
    config->struct_size = (uint32_t)sizeof(*config);
}

static void engine_teardown(dmsfz_engine *e)
{
    uint32_t i;

    dmsfz_bm_destroy(&e->map);
    dmsfz_slots_destroy(&e->slots);
    dmsfz_lock_delete(&e->plat, e->alloc_lock);
    dmsfz_lock_delete(&e->plat, e->notify_lock);
    for (i = 0; i < DMSFZ_MAX_LOCK_STRIPES; i++) {
        dmsfz_lock_delete(&e->plat, e->stripes[i]);
    }
}

dmsfz_status dmsfz_engine_create(const dmsfz_engine_config *config, dmsfz_engine **out_engine)
{
    dmsfz_engine *e;
    uint32_t block_size;
    uint32_t stripes;
    uint64_t nblocks;
    uint64_t max_cfg;
    uint64_t max_blocks;
    uint64_t warning;
    uint64_t critical;
    dmsfz_status st;
    uint32_t i;

    if (out_engine == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    *out_engine = NULL;
    if (config == NULL || config->struct_size != sizeof(dmsfz_engine_config) ||
        !dmsfz_platform_is_valid(&config->platform) || config->base.read == NULL ||
        config->backend.read == NULL || config->backend.write == NULL ||
        config->backend.flush == NULL || config->backend.destroy == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    if ((config->flags & ~DMSFZ_ENGINE_FLAG_DISCARD_NOOP) != 0) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    if (config->sector_size != 512u && config->sector_size != 4096u) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    block_size = config->block_size != 0 ? config->block_size : DMSFZ_DEFAULT_BLOCK_SIZE;
    if (!dmsfz_is_pow2_u32(block_size) || block_size < config->sector_size ||
        block_size > DMSFZ_MAX_BLOCK_SIZE) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    if (config->volume_size_bytes == 0 || config->volume_size_bytes > DMSFZ_MAX_VOLUME_BYTES ||
        (config->volume_size_bytes & (config->sector_size - 1u)) != 0) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    stripes = config->lock_stripes != 0 ? config->lock_stripes : DMSFZ_DEFAULT_LOCK_STRIPES;
    if (!dmsfz_is_pow2_u32(stripes) || stripes > DMSFZ_MAX_LOCK_STRIPES) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    nblocks = (config->volume_size_bytes + block_size - 1u) / block_size;

    max_cfg = config->overlay_max_bytes != 0 ? config->overlay_max_bytes : config->backend.capacity_bytes;
    if (max_cfg < block_size || max_cfg > config->backend.capacity_bytes) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    max_blocks = dmsfz_min_u64(max_cfg / block_size, nblocks);
    if (max_blocks == 0 || max_blocks > DMSFZ_MAX_OVERLAY_SLOTS) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    warning = config->warning_threshold_bytes != 0 ? config->warning_threshold_bytes
                                                   : max_cfg - max_cfg / 4u;
    critical = config->critical_threshold_bytes != 0 ? config->critical_threshold_bytes
                                                     : max_cfg - max_cfg / 10u;
    if (warning > critical || critical > max_cfg) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    e = (dmsfz_engine *)dmsfz_mem_alloc_zero(&config->platform, sizeof(*e), DMSFZ_TAG_ENGINE);
    if (e == NULL) {
        return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
    }
    e->plat = config->platform;
    e->base = config->base;
    e->backend = config->backend;
    e->volume_size = config->volume_size_bytes;
    e->nblocks = nblocks;
    e->sector_size = config->sector_size;
    e->block_size = block_size;
    e->block_shift = (uint32_t)dmsfz_ctz64(block_size);
    e->flags = config->flags;
    e->stripe_count = stripes;
    e->stripe_mask = stripes - 1u;
    e->max_blocks = max_blocks;
    e->max_bytes = max_blocks * block_size;
    e->warning_bytes = warning;
    e->critical_bytes = critical;
    e->event_fn = config->event_fn;
    e->event_context = config->event_context;
    e->latency_fn = config->latency_fn;
    e->latency_context = config->latency_context;
    e->level = DMSFZ_LEVEL_NORMAL;
    e->last_notified = DMSFZ_LEVEL_NORMAL;

    st = DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
    for (i = 0; i < stripes; i++) {
        e->stripes[i] = dmsfz_lock_new(&e->plat, DMSFZ_LOCK_RW);
        if (e->stripes[i] == NULL) {
            goto fail;
        }
    }
    e->alloc_lock = dmsfz_lock_new(&e->plat, DMSFZ_LOCK_SHORT);
    if (e->alloc_lock == NULL) {
        goto fail;
    }
    e->notify_lock = dmsfz_lock_new(&e->plat, DMSFZ_LOCK_RW);
    if (e->notify_lock == NULL) {
        goto fail;
    }
    st = dmsfz_bm_init(&e->map, &e->plat, nblocks);
    if (st != DMSFZ_STATUS_OK) {
        goto fail;
    }
    st = dmsfz_slots_init(&e->slots, &e->plat, (uint32_t)max_blocks);
    if (st != DMSFZ_STATUS_OK) {
        goto fail;
    }

    *out_engine = e;
    return DMSFZ_STATUS_OK;

fail:
    engine_teardown(e);
    dmsfz_mem_free(&config->platform, e, sizeof(*e), DMSFZ_TAG_ENGINE);
    return st;
}

void dmsfz_engine_destroy(dmsfz_engine *engine)
{
    dmsfz_platform plat;
    void (*backend_destroy)(void *);
    void *backend_context;

    if (engine == NULL) {
        return;
    }
    plat = engine->plat;
    backend_destroy = engine->backend.destroy;
    backend_context = engine->backend.context;

    engine_teardown(engine);
    dmsfz_mem_free(&plat, engine, sizeof(*engine), DMSFZ_TAG_ENGINE);
    backend_destroy(backend_context);
}

dmsfz_status dmsfz_engine_read(dmsfz_engine *engine, uint64_t offset, void *buffer, size_t length)
{
    uint64_t t0;
    dmsfz_status st;

    if (engine == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    t0 = latency_begin(engine);
    st = read_impl(engine, offset, buffer, length);
    latency_end(engine, DMSFZ_OP_READ, &engine->stats.read_latency, t0);
    return st;
}

dmsfz_status dmsfz_engine_write(dmsfz_engine *engine, uint64_t offset, const void *buffer, size_t length)
{
    uint64_t t0;
    dmsfz_status st;

    if (engine == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    t0 = latency_begin(engine);
    st = write_impl(engine, offset, buffer, length);
    latency_end(engine, DMSFZ_OP_WRITE, &engine->stats.write_latency, t0);
    return st;
}

dmsfz_status dmsfz_engine_flush(dmsfz_engine *engine)
{
    uint64_t t0;
    dmsfz_status st;

    if (engine == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    t0 = latency_begin(engine);
    stat_add(&engine->stats.flushes, 1);
    st = engine->backend.flush(engine->backend.context);
    if (st != DMSFZ_STATUS_OK) {
        st = DMSFZ_STATUS_OVERLAY_IO_ERROR;
        stat_add(&engine->stats.flush_errors, 1);
    }
    latency_end(engine, DMSFZ_OP_FLUSH, &engine->stats.flush_latency, t0);
    return st;
}

dmsfz_status dmsfz_engine_discard(dmsfz_engine *engine, uint64_t offset, uint64_t length)
{
    if (engine == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    return discard_impl(engine, offset, length);
}

void dmsfz_engine_get_overlay_status(const dmsfz_engine *engine, dmsfz_overlay_status *out_status)
{
    uint32_t used;
    uint32_t limit;
    uint32_t level;
    uint64_t map_mem;

    if (engine == NULL || out_status == NULL) {
        return;
    }
    dmsfz_lock_exclusive(&engine->plat, engine->alloc_lock);
    used = engine->slots.used;
    limit = engine->slots.limit;
    level = dmsfz_load32(&engine->level);
    map_mem = engine->slots.memory_bytes;
    dmsfz_unlock_exclusive(&engine->plat, engine->alloc_lock);
    map_mem += dmsfz_bm_memory_bytes(&engine->map);

    memset(out_status, 0, sizeof(*out_status));
    out_status->level = level;
    out_status->exhausted = level == DMSFZ_LEVEL_EXHAUSTED ? 1u : 0u;
    out_status->block_size = engine->block_size;
    out_status->max_blocks = engine->max_blocks;
    out_status->limit_blocks = limit;
    out_status->used_blocks = used;
    out_status->available_blocks = limit > used ? (uint64_t)(limit - used) : 0u;
    out_status->max_bytes = engine->max_bytes;
    out_status->used_bytes = (uint64_t)used * engine->block_size;
    out_status->available_bytes = out_status->available_blocks * engine->block_size;
    out_status->warning_bytes = engine->warning_bytes;
    out_status->critical_bytes = engine->critical_bytes;
    out_status->map_memory_bytes = map_mem;
    out_status->backend_memory_bytes =
        engine->backend.memory_bytes != NULL ? engine->backend.memory_bytes(engine->backend.context) : 0u;
}

/* The statistics block consists solely of 64-bit counters. */
_Static_assert(sizeof(dmsfz_engine_stats) % sizeof(uint64_t) == 0, "stats must be an array of u64");

void dmsfz_engine_get_stats(const dmsfz_engine *engine, dmsfz_engine_stats *out_stats)
{
    const volatile uint64_t *from;
    uint64_t *to;
    size_t i;
    size_t n = sizeof(dmsfz_engine_stats) / sizeof(uint64_t);

    if (engine == NULL || out_stats == NULL) {
        return;
    }
    from = (const volatile uint64_t *)&engine->stats;
    to = (uint64_t *)out_stats;
    for (i = 0; i < n; i++) {
        to[i] = dmsfz_load64(&from[i]);
    }
}

int dmsfz_engine_is_redirected(dmsfz_engine *engine, uint64_t offset)
{
    uint64_t b;
    uint32_t *leaf = NULL;
    int redirected = 0;

    if (engine == NULL || offset >= engine->volume_size) {
        return 0;
    }
    b = offset >> engine->block_shift;
    lock_blocks(engine, b, 1, 0);
    if (dmsfz_bm_get_leaf(&engine->map, b, 0, &leaf, NULL) == DMSFZ_STATUS_OK && leaf != NULL) {
        redirected = leaf[b & (DMSFZ_BM_LEAF_ENTRIES - 1u)] != DMSFZ_SLOT_NONE;
    }
    unlock_blocks(engine, b, 1, 0);
    return redirected;
}
