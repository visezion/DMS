/*
 * Internal: overlay slot allocator.
 *
 * One bit per slot in lazily allocated 4 KiB pages (32768 slots per page), plus
 * a first-free hint.  Allocation scans forward from the hint; freeing lowers the
 * hint, so freed slots are reused lowest first and the used area stays dense
 * (which keeps both the RAM backend and the overlay file compact).
 *
 * Why a bitmap and not a free list: freeing a slot never allocates memory (the
 * page that holds its bit already exists), so a discard can never fail for lack
 * of memory, and double frees are detectable.  Memory is 1 bit per slot ever
 * reached: 32 KiB per GiB of overlay at 4 KiB blocks.
 *
 * The "limit" is the allocation horizon: normally the configured maximum, but
 * lowered when the backing store reports it is physically full so that the
 * engine treats that point as its capacity.
 *
 * Not thread-safe: the engine serialises every call with its allocator lock.
 */
#ifndef DMSFZ_SLOTS_H
#define DMSFZ_SLOTS_H

#include "dmsfz_engine.h" /* DMSFZ_MAX_OVERLAY_SLOTS */
#include "dmsfz_internal.h"

#define DMSFZ_SLOTS_PAGE_BITS   15u
#define DMSFZ_SLOTS_PAGE_SLOTS  (1u << DMSFZ_SLOTS_PAGE_BITS)
#define DMSFZ_SLOTS_PAGE_WORDS  (DMSFZ_SLOTS_PAGE_SLOTS / 64u)
#define DMSFZ_SLOTS_PAGE_BYTES  (DMSFZ_SLOTS_PAGE_WORDS * sizeof(uint64_t))

typedef struct dmsfz_slotmap {
    const dmsfz_platform *plat;
    uint32_t max_slots;          /* configured capacity */
    uint32_t limit;              /* allocation horizon, <= max_slots */
    uint32_t used;               /* slots currently allocated (anywhere) */
    uint32_t hint;               /* no free slot exists below this index */
    uint32_t pages_len;
    uint64_t **pages;            /* pages_len entries, NULL until first needed */
    uint64_t memory_bytes;
} dmsfz_slotmap;

/* max_slots in [1, DMSFZ_MAX_OVERLAY_SLOTS].  Allocates only the page directory. */
dmsfz_status dmsfz_slots_init(dmsfz_slotmap *sm, const dmsfz_platform *plat, uint32_t max_slots);
void dmsfz_slots_destroy(dmsfz_slotmap *sm);

/* OVERLAY_FULL when no free slot exists below the limit;
 * INSUFFICIENT_RESOURCES when a bitmap page could not be allocated. */
dmsfz_status dmsfz_slots_alloc(dmsfz_slotmap *sm, uint32_t *slot);

/* Never allocates, never fails.  Freeing a slot that is not allocated is
 * ignored (and reported by the return value 0). */
int dmsfz_slots_free(dmsfz_slotmap *sm, uint32_t slot);

/* Lowers (never raises) the allocation horizon. */
void dmsfz_slots_lower_limit(dmsfz_slotmap *sm, uint32_t new_limit);

/* Slots that can still be allocated: limit - used, or 0. */
static inline uint32_t dmsfz_slots_available(const dmsfz_slotmap *sm)
{
    return sm->limit > sm->used ? sm->limit - sm->used : 0u;
}

#endif /* DMSFZ_SLOTS_H */
