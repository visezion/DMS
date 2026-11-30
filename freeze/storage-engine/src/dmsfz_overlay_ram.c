/*
 * RAM overlay backend: a sparse array of fixed-size chunks allocated on first
 * write through the platform shim.
 *
 * The engine hands out slots lowest-first, so overlay data is dense at the
 * bottom of the address space no matter how scattered the volume writes are;
 * at most one partially used chunk exists at the top.  Chunks are never
 * returned before destroy (a discard only recycles slots), which keeps readers
 * lock-free with respect to chunk lifetime.
 */
#include "dmsfz_engine.h"
#include "dmsfz_internal.h"

#define RAM_DEFAULT_CHUNK_BYTES  (1u << 20)
#define RAM_MIN_CHUNK_BYTES      4096u
#define RAM_MAX_DIR_ENTRIES      (1ull << 24)

typedef struct ram_overlay {
    dmsfz_platform plat;
    uint64_t capacity;
    uint32_t chunk_bytes;
    uint32_t chunk_shift;
    uint64_t dir_len;
    void *volatile *dir;
    volatile uint64_t chunks_allocated;
} ram_overlay;

static dmsfz_status ram_read(void *context, uint64_t offset, void *buffer, size_t length)
{
    ram_overlay *r = (ram_overlay *)context;
    uint8_t *dst = (uint8_t *)buffer;

    if (offset > r->capacity || (uint64_t)length > r->capacity - offset) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    while (length > 0) {
        uint64_t ci = offset >> r->chunk_shift;
        size_t co = (size_t)(offset & (r->chunk_bytes - 1u));
        size_t n = (size_t)r->chunk_bytes - co;
        const uint8_t *chunk;

        if (n > length) {
            n = length;
        }
        chunk = (const uint8_t *)dmsfz_load_ptr(&r->dir[ci]);
        if (chunk != NULL) {
            memcpy(dst, chunk + co, n);
        } else {
            memset(dst, 0, n); /* never written: defined as zeros */
        }
        dst += n;
        offset += n;
        length -= n;
    }
    return DMSFZ_STATUS_OK;
}

static dmsfz_status ram_write(void *context, uint64_t offset, const void *buffer, size_t length)
{
    ram_overlay *r = (ram_overlay *)context;
    const uint8_t *src = (const uint8_t *)buffer;

    if (offset > r->capacity || (uint64_t)length > r->capacity - offset) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    while (length > 0) {
        uint64_t ci = offset >> r->chunk_shift;
        size_t co = (size_t)(offset & (r->chunk_bytes - 1u));
        size_t n = (size_t)r->chunk_bytes - co;
        uint8_t *chunk;

        if (n > length) {
            n = length;
        }
        chunk = (uint8_t *)dmsfz_load_ptr(&r->dir[ci]);
        if (chunk == NULL) {
            uint8_t *fresh = (uint8_t *)dmsfz_mem_alloc_zero(&r->plat, r->chunk_bytes, DMSFZ_TAG_RAM);
            void *prev;

            if (fresh == NULL) {
                return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
            }
            prev = dmsfz_cas_ptr(&r->dir[ci], NULL, fresh);
            if (prev != NULL) {
                dmsfz_mem_free(&r->plat, fresh, r->chunk_bytes, DMSFZ_TAG_RAM);
                chunk = (uint8_t *)prev;
            } else {
                chunk = fresh;
                (void)dmsfz_add64(&r->chunks_allocated, 1u);
            }
        }
        memcpy(chunk + co, src, n);
        src += n;
        offset += n;
        length -= n;
    }
    return DMSFZ_STATUS_OK;
}

static dmsfz_status ram_flush(void *context)
{
    (void)context;
    return DMSFZ_STATUS_OK; /* volatile by nature: nothing to make durable */
}

static uint64_t ram_memory_bytes(void *context)
{
    ram_overlay *r = (ram_overlay *)context;
    return r->dir_len * sizeof(void *) + dmsfz_load64(&r->chunks_allocated) * r->chunk_bytes;
}

static void ram_destroy(void *context)
{
    ram_overlay *r = (ram_overlay *)context;
    uint64_t i;
    dmsfz_platform plat;

    if (r == NULL) {
        return;
    }
    plat = r->plat;
    for (i = 0; i < r->dir_len; i++) {
        dmsfz_mem_free(&plat, (void *)r->dir[i], r->chunk_bytes, DMSFZ_TAG_RAM);
    }
    dmsfz_mem_free(&plat, (void *)r->dir, (size_t)r->dir_len * sizeof(void *), DMSFZ_TAG_RAM);
    dmsfz_mem_free(&plat, r, sizeof(*r), DMSFZ_TAG_RAM);
}

dmsfz_status dmsfz_overlay_ram_preallocate(dmsfz_overlay_backend *backend)
{
    ram_overlay *r;
    uint64_t i;

    if (backend == NULL || backend->context == NULL || backend->read != ram_read) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    r = (ram_overlay *)backend->context;
    for (i = 0; i < r->dir_len; i++) {
        if (dmsfz_load_ptr(&r->dir[i]) == NULL) {
            uint8_t *fresh = (uint8_t *)dmsfz_mem_alloc_zero(&r->plat, r->chunk_bytes, DMSFZ_TAG_RAM);
            void *prev;

            if (fresh == NULL) {
                return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
            }
            prev = dmsfz_cas_ptr(&r->dir[i], NULL, fresh);
            if (prev != NULL) {
                dmsfz_mem_free(&r->plat, fresh, r->chunk_bytes, DMSFZ_TAG_RAM);
            } else {
                (void)dmsfz_add64(&r->chunks_allocated, 1u);
            }
        }
    }
    return DMSFZ_STATUS_OK;
}

dmsfz_status dmsfz_overlay_ram_create(const dmsfz_platform *platform,
                                      const dmsfz_ram_overlay_config *config,
                                      dmsfz_overlay_backend *out_backend)
{
    ram_overlay *r;
    uint32_t chunk_bytes;
    uint64_t dir_len;

    if (!dmsfz_platform_is_valid(platform) || config == NULL || out_backend == NULL ||
        config->capacity_bytes == 0) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    chunk_bytes = config->chunk_bytes != 0 ? config->chunk_bytes : RAM_DEFAULT_CHUNK_BYTES;
    if (!dmsfz_is_pow2_u32(chunk_bytes) || chunk_bytes < RAM_MIN_CHUNK_BYTES) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    if (config->capacity_bytes > UINT64_MAX - chunk_bytes) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    dir_len = (config->capacity_bytes + chunk_bytes - 1u) / chunk_bytes;
    if (dir_len > RAM_MAX_DIR_ENTRIES) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    r = (ram_overlay *)dmsfz_mem_alloc_zero(platform, sizeof(*r), DMSFZ_TAG_RAM);
    if (r == NULL) {
        return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
    }
    r->plat = *platform;
    r->capacity = config->capacity_bytes;
    r->chunk_bytes = chunk_bytes;
    r->chunk_shift = (uint32_t)dmsfz_ctz64(chunk_bytes);
    r->dir_len = dir_len;
    r->dir = (void *volatile *)dmsfz_mem_alloc_zero(platform, (size_t)dir_len * sizeof(void *),
                                                    DMSFZ_TAG_RAM);
    if (r->dir == NULL) {
        dmsfz_mem_free(platform, r, sizeof(*r), DMSFZ_TAG_RAM);
        return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
    }

    out_backend->context = r;
    out_backend->capacity_bytes = r->capacity;
    out_backend->read = ram_read;
    out_backend->write = ram_write;
    out_backend->flush = ram_flush;
    out_backend->destroy = ram_destroy;
    out_backend->memory_bytes = ram_memory_bytes;
    return DMSFZ_STATUS_OK;
}
