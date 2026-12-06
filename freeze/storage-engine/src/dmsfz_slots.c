/* Overlay slot allocator.  See dmsfz_slots.h. */
#include "dmsfz_slots.h"

dmsfz_status dmsfz_slots_init(dmsfz_slotmap *sm, const dmsfz_platform *plat, uint32_t max_slots)
{
    size_t dir_bytes;

    if (sm == NULL || !dmsfz_platform_is_valid(plat) || max_slots == 0 ||
        max_slots > DMSFZ_MAX_OVERLAY_SLOTS) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    memset(sm, 0, sizeof(*sm));
    sm->plat = plat;
    sm->max_slots = max_slots;
    sm->limit = max_slots;
    sm->pages_len = (uint32_t)(((uint64_t)max_slots + DMSFZ_SLOTS_PAGE_SLOTS - 1u) >>
                               DMSFZ_SLOTS_PAGE_BITS);

    dir_bytes = (size_t)sm->pages_len * sizeof(uint64_t *);
    sm->pages = (uint64_t **)dmsfz_mem_alloc_zero(plat, dir_bytes, DMSFZ_TAG_SLOTS);
    if (sm->pages == NULL) {
        return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
    }
    sm->memory_bytes = dir_bytes;
    return DMSFZ_STATUS_OK;
}

void dmsfz_slots_destroy(dmsfz_slotmap *sm)
{
    uint32_t i;

    if (sm == NULL || sm->pages == NULL) {
        return;
    }
    for (i = 0; i < sm->pages_len; i++) {
        dmsfz_mem_free(sm->plat, sm->pages[i], DMSFZ_SLOTS_PAGE_BYTES, DMSFZ_TAG_SLOTS);
    }
    dmsfz_mem_free(sm->plat, sm->pages, (size_t)sm->pages_len * sizeof(uint64_t *), DMSFZ_TAG_SLOTS);
    sm->pages = NULL;
    sm->memory_bytes = 0;
}

dmsfz_status dmsfz_slots_alloc(dmsfz_slotmap *sm, uint32_t *slot)
{
    uint64_t cand;

    if (sm->used >= sm->limit) {
        return DMSFZ_STATUS_OVERLAY_FULL;
    }

    cand = sm->hint;
    while (cand < sm->limit) {
        uint32_t pg = (uint32_t)(cand >> DMSFZ_SLOTS_PAGE_BITS);
        uint32_t bit = (uint32_t)(cand & (DMSFZ_SLOTS_PAGE_SLOTS - 1u));
        uint32_t w = bit >> 6;
        uint64_t *page = sm->pages[pg];
        uint64_t word;

        if (page == NULL) {
            page = (uint64_t *)dmsfz_mem_alloc_zero(sm->plat, DMSFZ_SLOTS_PAGE_BYTES, DMSFZ_TAG_SLOTS);
            if (page == NULL) {
                return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
            }
            sm->pages[pg] = page;
            sm->memory_bytes += DMSFZ_SLOTS_PAGE_BYTES;
        }

        /* Free bits at or after `cand` inside the first word, then whole words. */
        word = ~page[w] & (~0ull << (bit & 63u));
        for (;;) {
            if (word != 0) {
                uint32_t in_page = w * 64u + (uint32_t)dmsfz_ctz64(word);
                uint64_t found = ((uint64_t)pg << DMSFZ_SLOTS_PAGE_BITS) + in_page;

                if (found >= sm->limit) {
                    return DMSFZ_STATUS_OVERLAY_FULL;
                }
                page[in_page >> 6] |= 1ull << (in_page & 63u);
                sm->used++;
                sm->hint = (uint32_t)found + 1u;
                *slot = (uint32_t)found;
                return DMSFZ_STATUS_OK;
            }
            w++;
            if (w == DMSFZ_SLOTS_PAGE_WORDS) {
                break;
            }
            word = ~page[w];
        }
        cand = ((uint64_t)(pg + 1u)) << DMSFZ_SLOTS_PAGE_BITS;
    }
    return DMSFZ_STATUS_OVERLAY_FULL;
}

int dmsfz_slots_free(dmsfz_slotmap *sm, uint32_t slot)
{
    uint32_t pg = slot >> DMSFZ_SLOTS_PAGE_BITS;
    uint32_t bit = slot & (DMSFZ_SLOTS_PAGE_SLOTS - 1u);
    uint64_t *page;
    uint64_t mask;

    if (slot >= sm->max_slots) {
        return 0;
    }
    page = sm->pages[pg];
    if (page == NULL) {
        return 0;
    }
    mask = 1ull << (bit & 63u);
    if ((page[bit >> 6] & mask) == 0) {
        return 0;
    }
    page[bit >> 6] &= ~mask;
    sm->used--;
    if (slot < sm->hint) {
        sm->hint = slot;
    }
    return 1;
}

void dmsfz_slots_lower_limit(dmsfz_slotmap *sm, uint32_t new_limit)
{
    if (new_limit < sm->limit) {
        sm->limit = new_limit;
    }
}
