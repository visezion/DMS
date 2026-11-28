/* Reference model.  See test_model.h. */
#include "test_model.h"

#include <stdlib.h>
#include <string.h>

int model_init(model *m, rig *r)
{
    memset(m, 0, sizeof(*m));
    m->vsize = r->p.volume_size;
    m->sector = r->p.sector_size;
    m->block = r->p.block_size != 0 ? r->p.block_size : DMSFZ_DEFAULT_BLOCK_SIZE;
    m->nblocks = (m->vsize + m->block - 1u) / m->block;
    m->shadow = (uint8_t *)malloc((size_t)m->vsize);
    m->orig = (uint8_t *)malloc((size_t)m->vsize);
    m->mapped = (uint8_t *)calloc((size_t)m->nblocks, 1);
    if (m->shadow == NULL || m->orig == NULL || m->mapped == NULL) {
        model_free(m);
        return 0;
    }
    if (r->p.base_kind == TP_BASE_SYNTH) {
        tp_pattern(r->p.base_seed, 0, m->orig, (size_t)m->vsize);
    } else if (!tp_base_copy(&r->base, m->orig)) {
        model_free(m);
        return 0;
    }
    memcpy(m->shadow, m->orig, (size_t)m->vsize);
    return 1;
}

void model_free(model *m)
{
    free(m->shadow);
    free(m->orig);
    free(m->mapped);
    memset(m, 0, sizeof(*m));
}

void model_write(model *m, uint64_t offset, const uint8_t *data, size_t len)
{
    uint64_t b;

    if (len == 0) {
        return;
    }
    memcpy(m->shadow + offset, data, len);
    for (b = offset / m->block; b <= (offset + len - 1u) / m->block; b++) {
        if (!m->mapped[b]) {
            m->mapped[b] = 1;
            m->mapped_count++;
        }
    }
}

void model_discard(model *m, uint64_t offset, uint64_t len, int noop)
{
    uint64_t end = offset + len;
    uint64_t b;

    if (noop || len == 0) {
        return;
    }
    /* Blocks the range covers completely (a short last block counts when the
     * range reaches the end of the volume) return to the baseline. */
    for (b = 0; b < m->nblocks; b++) {
        uint64_t bs = model_block_start(m, b);
        uint64_t be = bs + model_block_len(m, b);

        if (offset <= bs && end >= be) {
            memcpy(m->shadow + bs, m->orig + bs, (size_t)(be - bs));
            if (m->mapped[b]) {
                m->mapped[b] = 0;
                m->mapped_count--;
            }
        }
    }
}

void model_resync_block(model *m, rig *r, uint64_t block)
{
    uint64_t bs = model_block_start(m, block);
    int now = dmsfz_engine_is_redirected(r->engine, bs);

    if (now && !m->mapped[block]) {
        m->mapped[block] = 1;
        m->mapped_count++;
    } else if (!now && m->mapped[block]) {
        m->mapped[block] = 0;
        m->mapped_count--;
    }
}

int model_verify(const model *m, rig *r, int check_accounting)
{
    uint64_t b;
    uint64_t counted = 0;

    if (!rig_compare(r, m->shadow, 0, (size_t)m->vsize)) {
        return 0;
    }
    for (b = 0; b < m->nblocks; b++) {
        int got = dmsfz_engine_is_redirected(r->engine, model_block_start(m, b));
        if (got != (m->mapped[b] != 0)) {
            printf("    model_verify: block %llu redirected=%d but model says %d\n",
                   (unsigned long long)b, got, m->mapped[b]);
            return 0;
        }
        counted += m->mapped[b] ? 1u : 0u;
    }
    if (check_accounting) {
        dmsfz_overlay_status st;
        dmsfz_engine_get_overlay_status(r->engine, &st);
        if (st.used_blocks != counted) {
            printf("    model_verify: used_blocks=%llu but %llu blocks are redirected\n",
                   (unsigned long long)st.used_blocks, (unsigned long long)counted);
            return 0;
        }
    }
    return 1;
}
