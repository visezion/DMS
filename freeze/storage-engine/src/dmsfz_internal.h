/*
 * Internal helpers shared by the core sources: little-endian serialisation,
 * overflow-checked arithmetic and thin wrappers over the platform shim.
 * Not part of the public API.
 */
#ifndef DMSFZ_INTERNAL_H
#define DMSFZ_INTERNAL_H

#include <stddef.h>
#include <stdint.h>
#include <string.h>

#include "dmsfz_atomic.h"
#include "dmsfz_types.h"

/* Marker for "no slot assigned" inside block-map leaves. */
#define DMSFZ_SLOT_NONE 0xFFFFFFFFu

/* ---- little endian ------------------------------------------------------ */

static inline void dmsfz_put_le32(uint8_t *p, uint32_t v)
{
    p[0] = (uint8_t)(v);
    p[1] = (uint8_t)(v >> 8);
    p[2] = (uint8_t)(v >> 16);
    p[3] = (uint8_t)(v >> 24);
}

static inline void dmsfz_put_le64(uint8_t *p, uint64_t v)
{
    dmsfz_put_le32(p, (uint32_t)v);
    dmsfz_put_le32(p + 4, (uint32_t)(v >> 32));
}

static inline uint32_t dmsfz_get_le32(const uint8_t *p)
{
    return (uint32_t)p[0] | ((uint32_t)p[1] << 8) | ((uint32_t)p[2] << 16) | ((uint32_t)p[3] << 24);
}

static inline uint64_t dmsfz_get_le64(const uint8_t *p)
{
    return (uint64_t)dmsfz_get_le32(p) | ((uint64_t)dmsfz_get_le32(p + 4) << 32);
}

/* ---- checked arithmetic (return non-zero on overflow) ------------------- */

static inline int dmsfz_add_overflow_u64(uint64_t a, uint64_t b, uint64_t *result)
{
    *result = a + b;
    return *result < a;
}

static inline int dmsfz_mul_overflow_u64(uint64_t a, uint64_t b, uint64_t *result)
{
    if (a != 0 && b > UINT64_MAX / a) {
        return 1;
    }
    *result = a * b;
    return 0;
}

static inline int dmsfz_is_pow2_u32(uint32_t v)
{
    return v != 0 && (v & (v - 1u)) == 0;
}

static inline uint64_t dmsfz_min_u64(uint64_t a, uint64_t b)
{
    return a < b ? a : b;
}

static inline uint64_t dmsfz_max_u64(uint64_t a, uint64_t b)
{
    return a > b ? a : b;
}

/* ---- platform wrappers -------------------------------------------------- */

static inline int dmsfz_platform_is_valid(const dmsfz_platform *p)
{
    return p != NULL && p->alloc != NULL && p->free != NULL && p->lock_create != NULL &&
           p->lock_destroy != NULL && p->lock_acquire_shared != NULL &&
           p->lock_release_shared != NULL && p->lock_acquire_exclusive != NULL &&
           p->lock_release_exclusive != NULL;
}

static inline void *dmsfz_mem_alloc(const dmsfz_platform *p, size_t size, uint32_t tag)
{
    return p->alloc(p->context, size, tag);
}

/* Allocation whose contents are zeroed. */
static inline void *dmsfz_mem_alloc_zero(const dmsfz_platform *p, size_t size, uint32_t tag)
{
    void *m = p->alloc(p->context, size, tag);
    if (m != NULL) {
        memset(m, 0, size);
    }
    return m;
}

static inline void dmsfz_mem_free(const dmsfz_platform *p, void *ptr, size_t size, uint32_t tag)
{
    if (ptr != NULL) {
        p->free(p->context, ptr, size, tag);
    }
}

static inline void *dmsfz_lock_new(const dmsfz_platform *p, dmsfz_lock_kind kind)
{
    return p->lock_create(p->context, kind);
}

static inline void dmsfz_lock_delete(const dmsfz_platform *p, void *lock)
{
    if (lock != NULL) {
        p->lock_destroy(p->context, lock);
    }
}

static inline void dmsfz_lock_shared(const dmsfz_platform *p, void *lock)
{
    p->lock_acquire_shared(p->context, lock);
}

static inline void dmsfz_unlock_shared(const dmsfz_platform *p, void *lock)
{
    p->lock_release_shared(p->context, lock);
}

static inline void dmsfz_lock_exclusive(const dmsfz_platform *p, void *lock)
{
    p->lock_acquire_exclusive(p->context, lock);
}

static inline void dmsfz_unlock_exclusive(const dmsfz_platform *p, void *lock)
{
    p->lock_release_exclusive(p->context, lock);
}

#endif /* DMSFZ_INTERNAL_H */
