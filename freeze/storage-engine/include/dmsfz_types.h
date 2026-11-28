/*
 * DMS Freeze storage engine - common public types.
 *
 * Kernel-compatible subset of C17: no CRT heap, no stdio, no errno, no
 * recursion, no floating point, no VLAs.  Everything that touches the outside
 * world (memory, locks, clock, files, the base device) goes through the
 * structures declared here.  See freeze/docs/STORAGE_ENGINE_DESIGN.md.
 */
#ifndef DMSFZ_TYPES_H
#define DMSFZ_TYPES_H

#include <stddef.h>
#include <stdint.h>

#ifdef __cplusplus
extern "C" {
#endif

/* ------------------------------------------------------------------------ */
/* Status codes                                                              */
/* ------------------------------------------------------------------------ */

typedef int32_t dmsfz_status;

enum dmsfz_status_codes {
    DMSFZ_STATUS_OK                     = 0,
    /* Misaligned request, NULL pointer, bad configuration value. */
    DMSFZ_STATUS_INVALID_PARAMETER      = 1,
    /* Request extends beyond the end of the volume. */
    DMSFZ_STATUS_OUT_OF_RANGE           = 2,
    /* An allocation through the platform shim failed. */
    DMSFZ_STATUS_INSUFFICIENT_RESOURCES = 3,
    /* No overlay space left (or backing store full).  Writes only; reads and
     * discards keep working.  The baseline is never written instead. */
    DMSFZ_STATUS_OVERLAY_FULL           = 4,
    /* The base-device read callback failed. */
    DMSFZ_STATUS_BASE_IO_ERROR          = 5,
    /* The overlay backend (RAM/file) failed. */
    DMSFZ_STATUS_OVERLAY_IO_ERROR       = 6,
    /* The control-block medium failed (read, write or flush). */
    DMSFZ_STATUS_CTL_IO_ERROR           = 7,
    /* An on-disk structure failed validation. */
    DMSFZ_STATUS_CORRUPT                = 8,
    /* Unknown format version / unsupported value. */
    DMSFZ_STATUS_UNSUPPORTED            = 9,
    /* Operation not valid in the current state. */
    DMSFZ_STATUS_BAD_STATE              = 10,
    /* Checked arithmetic overflowed. */
    DMSFZ_STATUS_OVERFLOW               = 11
};

#define DMSFZ_SUCCEEDED(s) ((s) == DMSFZ_STATUS_OK)
#define DMSFZ_FAILED(s)    ((s) != DMSFZ_STATUS_OK)

/* Static, NUL-terminated name of a status code ("DMSFZ_STATUS_OK", ...).
 * Never returns NULL. */
const char *dmsfz_status_string(dmsfz_status status);

/* ------------------------------------------------------------------------ */
/* Platform shim                                                             */
/* ------------------------------------------------------------------------ */

/* Pool tags passed to the allocator (four ASCII characters, little endian as
 * the Windows kernel prints them reversed; any value is acceptable). */
#define DMSFZ_MAKE_TAG(a, b, c, d) \
    ((uint32_t)(uint8_t)(a) | ((uint32_t)(uint8_t)(b) << 8) | \
     ((uint32_t)(uint8_t)(c) << 16) | ((uint32_t)(uint8_t)(d) << 24))

#define DMSFZ_TAG_ENGINE  DMSFZ_MAKE_TAG('D', 'F', 'Z', 'e')
#define DMSFZ_TAG_MAP     DMSFZ_MAKE_TAG('D', 'F', 'Z', 'm')
#define DMSFZ_TAG_SLOTS   DMSFZ_MAKE_TAG('D', 'F', 'Z', 's')
#define DMSFZ_TAG_RAM     DMSFZ_MAKE_TAG('D', 'F', 'Z', 'r')
#define DMSFZ_TAG_DISK    DMSFZ_MAKE_TAG('D', 'F', 'Z', 'd')
#define DMSFZ_TAG_SCRATCH DMSFZ_MAKE_TAG('D', 'F', 'Z', 'x')
#define DMSFZ_TAG_CTL     DMSFZ_MAKE_TAG('D', 'F', 'Z', 'c')

typedef enum dmsfz_lock_kind {
    /* Reader/writer lock that may be held across blocking I/O (the lock
     * striping array and the event-delivery lock).  Kernel: push lock or
     * ERESOURCE, IRQL <= APC_LEVEL. */
    DMSFZ_LOCK_RW = 0,
    /* Lock protecting a short, bounded, non-blocking critical section (the
     * slot allocator).  shared == exclusive is acceptable.  Kernel: may be a
     * spin lock or a push lock. */
    DMSFZ_LOCK_SHORT = 1
} dmsfz_lock_kind;

/*
 * Everything the core needs from its environment.  All callbacks are invoked
 * at the caller's IRQL, which for the reference driver design is
 * PASSIVE_LEVEL (requests are queued to worker threads).  No callback may
 * call back into the same engine.
 */
typedef struct dmsfz_platform {
    void *context;

    /* Returns NULL on failure.  Memory must be nonpaged in a kernel build.
     * The core never assumes the memory is zeroed. */
    void *(*alloc)(void *context, size_t size, uint32_t tag);
    /* `size` and `tag` are the values passed to alloc(). */
    void  (*free)(void *context, void *ptr, size_t size, uint32_t tag);

    /* Returns an opaque lock handle, or NULL on failure. */
    void *(*lock_create)(void *context, dmsfz_lock_kind kind);
    void  (*lock_destroy)(void *context, void *lock);
    void  (*lock_acquire_shared)(void *context, void *lock);
    void  (*lock_release_shared)(void *context, void *lock);
    void  (*lock_acquire_exclusive)(void *context, void *lock);
    void  (*lock_release_exclusive)(void *context, void *lock);

    /* Optional (may be NULL): monotonic clock in nanoseconds.  Used only for
     * latency statistics. */
    uint64_t (*now_ns)(void *context);
} dmsfz_platform;

/* ------------------------------------------------------------------------ */
/* File-like medium                                                          */
/* ------------------------------------------------------------------------ */

/*
 * Positional, synchronous byte-addressed medium.  Used for the disk overlay
 * backend and for the control block.  Alignment requirements of the real
 * device (for example 4 KiB for unbuffered I/O) are the shim's business; the
 * core only issues sector-multiple, sector-aligned requests to the control
 * block (4096-byte slot images).
 *
 * IMPORTANT (kernel): a file-like medium must never be reached through the
 * protected volume's own stack, otherwise a write to the overlay would be
 * redirected into the overlay again.  See the design document.
 */
typedef struct dmsfz_file_ops {
    void *context;
    /* Must fail (not return short data) when the range is not fully readable. */
    dmsfz_status (*read)(void *context, uint64_t offset, void *buffer, size_t length);
    dmsfz_status (*write)(void *context, uint64_t offset, const void *buffer, size_t length);
    /* Makes every write that completed before the call durable. */
    dmsfz_status (*flush)(void *context);
    /* Current length in bytes.  Required by the disk overlay, not by ctl. */
    dmsfz_status (*get_size)(void *context, uint64_t *size);
    /* Optional (may be NULL): truncate/extend.  Used to release a stale
     * overlay's space when it is discarded. */
    dmsfz_status (*set_size)(void *context, uint64_t size);
} dmsfz_file_ops;

#ifdef __cplusplus
}
#endif

#endif /* DMSFZ_TYPES_H */
