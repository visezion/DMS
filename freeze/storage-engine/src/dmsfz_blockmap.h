/*
 * Internal: lazily allocated radix map  volume block -> overlay slot.
 *
 * Shape (all node sizes are small and fixed, so there is never a large
 * contiguous allocation and nothing proportional to the volume size is
 * allocated up front):
 *
 *   leaf       64 x uint32_t slot number          256 bytes   covers 64 blocks
 *   interior  512 x pointer                      4096 bytes   (8 bytes each)
 *   root      <= 512 x pointer, sized from the volume at init
 *
 * A 2 TiB volume with 4 KiB blocks (2^29 blocks) needs 3 pointer levels and a
 * 32-entry root.  Dense overlay usage costs about 4.13 bytes per redirected
 * block; the worst case (every redirected block in its own leaf) is about 270
 * bytes per redirected block plus the shared interior nodes.
 *
 * Concurrency contract:
 *   - Node pointers are published with a CAS and read with acquire loads, and
 *     nodes are never freed before dmsfz_bm_destroy().  get_leaf() is
 *     therefore safe to call concurrently from any number of threads.
 *   - The 32-bit entries inside a leaf are NOT synchronised here: the engine
 *     protects each entry with the stripe lock of the block it belongs to.
 */
#ifndef DMSFZ_BLOCKMAP_H
#define DMSFZ_BLOCKMAP_H

#include "dmsfz_internal.h"

#define DMSFZ_BM_LEAF_BITS     6u
#define DMSFZ_BM_LEAF_ENTRIES  (1u << DMSFZ_BM_LEAF_BITS)
#define DMSFZ_BM_NODE_BITS     9u
#define DMSFZ_BM_NODE_FANOUT   (1u << DMSFZ_BM_NODE_BITS)
#define DMSFZ_BM_MAX_LEVELS    8u

typedef struct dmsfz_blockmap {
    const dmsfz_platform *plat;
    uint64_t nblocks;
    uint32_t levels;                          /* pointer levels, >= 1 */
    uint32_t root_entries;
    uint32_t shift[DMSFZ_BM_MAX_LEVELS + 1];  /* shift[l] for l = 1..levels */
    void *volatile *root;
    volatile uint64_t memory_bytes;           /* root + every node ever published */
    volatile uint64_t leaf_count;
} dmsfz_blockmap;

/* nblocks >= 1.  Allocates only the root array. */
dmsfz_status dmsfz_bm_init(dmsfz_blockmap *map, const dmsfz_platform *plat, uint64_t nblocks);

/* Frees every node.  Not thread-safe. */
void dmsfz_bm_destroy(dmsfz_blockmap *map);

/*
 * Finds the leaf covering `block` (entries [block & ~63 .. block | 63]; the
 * entry for `block` is leaf[block & 63]).
 *
 *   create != 0 : missing nodes are allocated (INSUFFICIENT_RESOURCES on
 *                 failure, in which case the map is unchanged apart from
 *                 fully published empty nodes).  *leaf is non-NULL on OK.
 *   create == 0 : *leaf is NULL when the leaf does not exist, and, if
 *                 skip_to != NULL, *skip_to receives the first block index
 *                 beyond the missing subtree, so callers can jump over empty
 *                 regions in O(height).
 *
 * `block` must be < nblocks (INVALID_PARAMETER otherwise).  Unmapped entries
 * hold DMSFZ_SLOT_NONE.
 */
dmsfz_status dmsfz_bm_get_leaf(dmsfz_blockmap *map, uint64_t block, int create,
                               uint32_t **leaf, uint64_t *skip_to);

static inline uint64_t dmsfz_bm_memory_bytes(const dmsfz_blockmap *map)
{
    return dmsfz_load64(&map->memory_bytes);
}

static inline uint64_t dmsfz_bm_leaf_count(const dmsfz_blockmap *map)
{
    return dmsfz_load64(&map->leaf_count);
}

#endif /* DMSFZ_BLOCKMAP_H */
