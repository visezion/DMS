/* Lazily allocated radix block map.  See dmsfz_blockmap.h. */
#include "dmsfz_blockmap.h"

#define BM_LEAF_BYTES   ((size_t)DMSFZ_BM_LEAF_ENTRIES * sizeof(uint32_t))
#define BM_NODE_BYTES   ((size_t)DMSFZ_BM_NODE_FANOUT * sizeof(void *))

dmsfz_status dmsfz_bm_init(dmsfz_blockmap *map, const dmsfz_platform *plat, uint64_t nblocks)
{
    uint32_t total_bits;
    uint32_t levels;
    uint32_t l;
    size_t root_bytes;

    if (map == NULL || !dmsfz_platform_is_valid(plat) || nblocks == 0) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    memset(map, 0, sizeof(*map));
    map->plat = plat;
    map->nblocks = nblocks;

    /* Bits needed to index blocks 0 .. nblocks-1. */
    total_bits = (nblocks <= 1) ? 0u : (uint32_t)dmsfz_log2_64(nblocks - 1) + 1u;

    levels = 1;
    while (DMSFZ_BM_LEAF_BITS + levels * DMSFZ_BM_NODE_BITS < total_bits) {
        levels++;
    }
    if (levels > DMSFZ_BM_MAX_LEVELS) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    map->levels = levels;
    for (l = 1; l <= levels; l++) {
        map->shift[l] = DMSFZ_BM_LEAF_BITS + (l - 1u) * DMSFZ_BM_NODE_BITS;
    }
    map->root_entries = (uint32_t)(((nblocks - 1) >> map->shift[levels]) + 1u);

    root_bytes = (size_t)map->root_entries * sizeof(void *);
    map->root = (void *volatile *)dmsfz_mem_alloc_zero(plat, root_bytes, DMSFZ_TAG_MAP);
    if (map->root == NULL) {
        return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
    }
    map->memory_bytes = root_bytes;
    return DMSFZ_STATUS_OK;
}

void dmsfz_bm_destroy(dmsfz_blockmap *map)
{
    /* Iterative post-order walk with an explicit, bounded stack (no recursion). */
    void *volatile *arr[DMSFZ_BM_MAX_LEVELS + 2];
    uint32_t idx[DMSFZ_BM_MAX_LEVELS + 2];
    uint32_t lvl;

    if (map == NULL || map->root == NULL) {
        return;
    }

    lvl = map->levels;
    arr[lvl] = map->root;
    idx[lvl] = 0;

    while (lvl <= map->levels) {
        uint32_t len = (lvl == map->levels) ? map->root_entries : DMSFZ_BM_NODE_FANOUT;

        if (idx[lvl] >= len) {
            if (lvl < map->levels) {
                dmsfz_mem_free(map->plat, (void *)arr[lvl], BM_NODE_BYTES, DMSFZ_TAG_MAP);
            }
            lvl++;
            continue;
        }
        {
            void *child = (void *)arr[lvl][idx[lvl]];
            idx[lvl]++;
            if (child == NULL) {
                continue;
            }
            if (lvl == 1) {
                dmsfz_mem_free(map->plat, child, BM_LEAF_BYTES, DMSFZ_TAG_MAP);
            } else {
                lvl--;
                arr[lvl] = (void *volatile *)child;
                idx[lvl] = 0;
            }
        }
    }

    dmsfz_mem_free(map->plat, (void *)map->root, (size_t)map->root_entries * sizeof(void *),
                   DMSFZ_TAG_MAP);
    map->root = NULL;
    map->memory_bytes = 0;
    map->leaf_count = 0;
}

dmsfz_status dmsfz_bm_get_leaf(dmsfz_blockmap *map, uint64_t block, int create,
                               uint32_t **leaf, uint64_t *skip_to)
{
    void *volatile *arr;
    uint32_t l;

    *leaf = NULL;
    if (block >= map->nblocks) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    arr = map->root;
    for (l = map->levels; l >= 1; l--) {
        uint32_t index = (uint32_t)((block >> map->shift[l]) & (DMSFZ_BM_NODE_FANOUT - 1u));
        void *child = dmsfz_load_ptr(&arr[index]);

        if (child == NULL) {
            size_t bytes;
            void *fresh;
            void *prev;

            if (!create) {
                if (skip_to != NULL) {
                    uint64_t step = 1ull << map->shift[l];
                    uint64_t base = block & ~(step - 1u);
                    *skip_to = (base > UINT64_MAX - step) ? UINT64_MAX : base + step;
                }
                return DMSFZ_STATUS_OK;
            }

            bytes = (l == 1) ? BM_LEAF_BYTES : BM_NODE_BYTES;
            fresh = dmsfz_mem_alloc(map->plat, bytes, DMSFZ_TAG_MAP);
            if (fresh == NULL) {
                return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
            }
            /* Leaves start fully unmapped, interior nodes fully empty. */
            memset(fresh, (l == 1) ? 0xFF : 0x00, bytes);

            prev = dmsfz_cas_ptr(&arr[index], NULL, fresh);
            if (prev != NULL) {
                /* Lost the race: another thread published a node first. */
                dmsfz_mem_free(map->plat, fresh, bytes, DMSFZ_TAG_MAP);
                child = prev;
            } else {
                child = fresh;
                (void)dmsfz_add64(&map->memory_bytes, (uint64_t)bytes);
                if (l == 1) {
                    (void)dmsfz_add64(&map->leaf_count, 1u);
                }
            }
        }

        if (l == 1) {
            *leaf = (uint32_t *)child;
            return DMSFZ_STATUS_OK;
        }
        arr = (void *volatile *)child;
    }

    return DMSFZ_STATUS_INVALID_PARAMETER; /* unreachable: levels >= 1 */
}
