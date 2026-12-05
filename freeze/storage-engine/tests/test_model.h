/*
 * Reference model for model-based testing: a plain shadow buffer that applies
 * the documented semantics of read / write / discard with no cleverness.
 * Test-only code.
 */
#ifndef TEST_MODEL_H
#define TEST_MODEL_H

#include "test_rig.h"

typedef struct model {
    uint64_t vsize;
    uint32_t sector;
    uint32_t block;
    uint64_t nblocks;
    uint8_t *shadow;   /* what a read must return right now */
    uint8_t *orig;     /* the baseline */
    uint8_t *mapped;   /* per block: has the engine redirected it? */
    uint64_t mapped_count;
} model;

/* Allocates the buffers and loads the baseline from the rig's base device. */
int model_init(model *m, rig *r);
void model_free(model *m);

/* A write that the engine accepted. */
void model_write(model *m, uint64_t offset, const uint8_t *data, size_t len);
/* A discard that the engine accepted (drop policy unless `noop`). */
void model_discard(model *m, uint64_t offset, uint64_t len, int noop);
/* Marks every block in [offset, offset+len) as redirected without touching data
 * (used after a failed write whose outcome was resynchronised from the engine). */
void model_resync_block(model *m, rig *r, uint64_t block);

static inline uint64_t model_block_start(const model *m, uint64_t b)
{
    return b * (uint64_t)m->block;
}

static inline uint32_t model_block_len(const model *m, uint64_t b)
{
    uint64_t rem = m->vsize - model_block_start(m, b);
    return rem < m->block ? (uint32_t)rem : m->block;
}

/* Random sector-aligned range inside the volume, at most `max_sectors` long. */
static inline void model_rand_range(tf_rng *rng, const model *m, uint64_t *off, size_t *len,
                                    size_t max_sectors)
{
    uint64_t nsec = m->vsize / m->sector;
    uint64_t s0 = tf_rng_below(rng, nsec);
    uint64_t room = nsec - s0;
    uint64_t n;

    if (room > max_sectors) {
        room = max_sectors;
    }
    n = tf_rng_range(rng, 1, room);
    *off = s0 * m->sector;
    *len = (size_t)(n * m->sector);
}

/* Full-volume read through the engine compared with the shadow, plus the
 * redirected-block bookkeeping (`is_redirected`, used_blocks).  Returns 1 if all
 * is consistent; prints the first problem otherwise. */
int model_verify(const model *m, rig *r, int check_accounting);

#endif /* TEST_MODEL_H */
