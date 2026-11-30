/*
 * DMS Freeze storage engine - block-level copy-on-write overlay core.
 *
 * One engine instance protects one volume.  Every write is redirected into an
 * overlay; reads return overlay data for redirected blocks and baseline data
 * for everything else.  There is NO write path to the baseline: the base
 * device is described by dmsfz_base_ops, which has a read callback and
 * nothing else.  When the overlay is full the engine enters the documented
 * EXHAUSTED state (writes fail with DMSFZ_STATUS_OVERLAY_FULL, reads and
 * discards keep working); it never falls back to writing the baseline.
 *
 * Whether a volume is protected at all in a given boot session (frozen or
 * thawed) is decided by the persistent control block (dmsfz_ctl.h) before an
 * engine is created.  An engine instance has exactly one behaviour.
 *
 * Request semantics are those of a block device:
 *   - offsets and lengths are 64-bit and must be multiples of the sector size
 *     (INVALID_PARAMETER otherwise), and must lie inside the volume
 *     (OUT_OF_RANGE otherwise);
 *   - a request is NOT atomic as a whole, but every block is: a reader never
 *     observes a half-written block;
 *   - after a failed write the affected range holds, per block, either its old
 *     or its new content (a failed in-place overwrite can leave that block's
 *     sectors partially updated, exactly like a failed write to a disk).
 *
 * Full details: freeze/docs/STORAGE_ENGINE_DESIGN.md.
 */
#ifndef DMSFZ_ENGINE_H
#define DMSFZ_ENGINE_H

#include "dmsfz_types.h"

#ifdef __cplusplus
extern "C" {
#endif

/* ------------------------------------------------------------------------ */
/* Limits                                                                    */
/* ------------------------------------------------------------------------ */

#define DMSFZ_DEFAULT_BLOCK_SIZE     4096u
#define DMSFZ_MAX_BLOCK_SIZE         (1u << 20)
#define DMSFZ_MAX_LOCK_STRIPES       64u
#define DMSFZ_DEFAULT_LOCK_STRIPES   64u
/* 4 EiB; keeps every block-offset computation far from 64-bit overflow. */
#define DMSFZ_MAX_VOLUME_BYTES       (1ull << 62)
/* Overlay slots are 32-bit; 0xFFFFFFFF is the "unmapped" marker. */
#define DMSFZ_MAX_OVERLAY_SLOTS      0xFFFFFFFEu

/* ------------------------------------------------------------------------ */
/* Base device (read only by construction)                                   */
/* ------------------------------------------------------------------------ */

typedef struct dmsfz_base_ops {
    void *context;
    /* Reads exactly `length` bytes at `offset` or fails.  Must be safe to call
     * concurrently.  There is deliberately no write callback. */
    dmsfz_status (*read)(void *context, uint64_t offset, void *buffer, size_t length);
} dmsfz_base_ops;

/* ------------------------------------------------------------------------ */
/* Overlay backends                                                          */
/* ------------------------------------------------------------------------ */

/*
 * A backend is a flat, byte-addressed store of `capacity_bytes`.  The engine
 * carves it into block-sized slots and tracks which slot belongs to which
 * volume block; a backend knows nothing about blocks.  Callbacks must be safe
 * to call concurrently for disjoint ranges.
 *
 * Allowed failure codes from read/write: OVERLAY_IO_ERROR, OVERLAY_FULL
 * (backing store out of space), INSUFFICIENT_RESOURCES.  Anything else is
 * reported to the caller as OVERLAY_IO_ERROR.
 */
typedef struct dmsfz_overlay_backend {
    void *context;
    uint64_t capacity_bytes;
    dmsfz_status (*read)(void *context, uint64_t offset, void *buffer, size_t length);
    dmsfz_status (*write)(void *context, uint64_t offset, const void *buffer, size_t length);
    dmsfz_status (*flush)(void *context);
    /* Releases the backend object and any memory it owns (not the file). */
    void (*destroy)(void *context);
    /* Optional (may be NULL): nonpaged memory the backend currently holds. */
    uint64_t (*memory_bytes)(void *context);
} dmsfz_overlay_backend;

/* RAM backend: lazily allocated chunks obtained through the platform shim. */
typedef struct dmsfz_ram_overlay_config {
    uint64_t capacity_bytes;   /* > 0 */
    uint32_t chunk_bytes;      /* 0 = 1 MiB; otherwise a power of two >= 4096 */
} dmsfz_ram_overlay_config;

dmsfz_status dmsfz_overlay_ram_create(const dmsfz_platform *platform,
                                      const dmsfz_ram_overlay_config *config,
                                      dmsfz_overlay_backend *out_backend);

/*
 * Commits every chunk of a RAM backend now, so that no later write can fail for lack of memory or has to allocate (used for the system
 * volume, whose write path must not depend on the memory manager).  OK, INSUFFICIENT_RESOURCES (chunks allocated so far stay owned by
 * the backend; destroy it) or INVALID_PARAMETER (not a RAM backend).  Idempotent.
 */
dmsfz_status dmsfz_overlay_ram_preallocate(dmsfz_overlay_backend *backend);

/*
 * Disk backend: slot store over a file-like medium.
 *
 *   offset 0                : 128-byte header (+ zero padding to 4096)
 *   data_offset             : max(4096, block_size)
 *   data_offset + n*block   : slot n
 *
 * Creating the backend ALWAYS discards whatever the medium held (see
 * dmsfz_disk_overlay_info.previous_state for why) and writes a fresh header
 * carrying the identity of the current session.  Nothing in the file is ever
 * read back as overlay data: the block map lives in RAM only, so an overlay
 * file cannot be merged into or reused by another session.
 */
#define DMSFZ_OVERLAY_HEADER_SIZE  128u
#define DMSFZ_OVERLAY_HEADER_REGION 4096u
#define DMSFZ_OVERLAY_VERSION      1u

typedef struct dmsfz_overlay_header {
    uint32_t version;
    uint32_t header_size;
    uint8_t  volume_id[16];
    uint64_t volume_size_bytes;
    uint32_t sector_size;
    uint32_t block_size;
    uint64_t session_generation;
    uint8_t  boot_id[16];
    uint64_t capacity_bytes;
    uint64_t data_offset;
    uint32_t flags;
} dmsfz_overlay_header;

/* Serialises a header (little endian, CRC32C at offset 124 over bytes
 * [0,124)).  `out` receives exactly DMSFZ_OVERLAY_HEADER_SIZE bytes. */
void dmsfz_overlay_header_encode(const dmsfz_overlay_header *header, uint8_t *out);

/* Validates and parses.  Returns OK, CORRUPT (bad magic/size/CRC) or
 * UNSUPPORTED (valid CRC, unknown version).  On CORRUPT the output is
 * untouched. */
dmsfz_status dmsfz_overlay_header_decode(const uint8_t *in, dmsfz_overlay_header *header);

typedef struct dmsfz_disk_overlay_config {
    dmsfz_file_ops file;          /* read, write, flush, get_size required */
    uint64_t capacity_bytes;      /* maximum slot-area size; >= block_size */
    uint32_t block_size;
    uint32_t sector_size;
    uint64_t volume_size_bytes;
    uint8_t  volume_id[16];       /* GUID / serial of the protected volume */
    uint64_t session_generation;  /* from dmsfz_ctl (boot generation) */
    uint8_t  boot_id[16];         /* random per boot */
} dmsfz_disk_overlay_config;

/* What the medium held before this session took it over.  Every value except
 * FRESH means data was present and has been discarded. */
typedef enum dmsfz_overlay_previous_state {
    DMSFZ_OVL_PREV_FRESH = 0,            /* empty / all-zero header region */
    DMSFZ_OVL_PREV_STALE_SESSION = 1,    /* valid header, older generation (normal case) */
    DMSFZ_OVL_PREV_SAME_SESSION = 2,     /* valid header, same generation and boot id */
    DMSFZ_OVL_PREV_FUTURE_SESSION = 3,   /* valid header, newer generation (rollback?) */
    DMSFZ_OVL_PREV_OTHER_VOLUME = 4,     /* valid header for a different volume or geometry */
    DMSFZ_OVL_PREV_BAD_VERSION = 5,      /* valid CRC, unknown format version */
    DMSFZ_OVL_PREV_BAD_MAGIC = 6,        /* not an overlay header */
    DMSFZ_OVL_PREV_BAD_CRC = 7,          /* magic matches, CRC wrong: torn or corrupt */
    DMSFZ_OVL_PREV_READ_ERROR = 8        /* old header could not be read */
} dmsfz_overlay_previous_state;

typedef struct dmsfz_disk_overlay_info {
    uint32_t previous_state;      /* dmsfz_overlay_previous_state */
    uint32_t truncated;           /* 1 if the old data area was released via set_size */
    uint64_t previous_generation; /* valid for STALE/SAME/FUTURE/OTHER_VOLUME */
} dmsfz_disk_overlay_info;

/* `out_info` may be NULL. */
dmsfz_status dmsfz_overlay_disk_create(const dmsfz_platform *platform,
                                       const dmsfz_disk_overlay_config *config,
                                       dmsfz_overlay_backend *out_backend,
                                       dmsfz_disk_overlay_info *out_info);

/* ------------------------------------------------------------------------ */
/* Usage levels, events, statistics                                          */
/* ------------------------------------------------------------------------ */

typedef enum dmsfz_overlay_level {
    DMSFZ_LEVEL_NORMAL = 0,
    DMSFZ_LEVEL_WARNING = 1,     /* used >= warning threshold */
    DMSFZ_LEVEL_CRITICAL = 2,    /* used >= critical threshold */
    DMSFZ_LEVEL_EXHAUSTED = 3    /* no overlay block left; all writes fail */
} dmsfz_overlay_level;

typedef struct dmsfz_overlay_event {
    uint32_t old_level;          /* dmsfz_overlay_level */
    uint32_t new_level;          /* differs from old_level by exactly one step */
    uint64_t used_bytes;         /* snapshot when the event is delivered */
    uint64_t max_bytes;
} dmsfz_overlay_event;

/*
 * Level-change notification.  Delivered synchronously on the thread that
 * caused the change, after all engine locks except the delivery lock have been
 * released, strictly in order, one step at a time (a jump from NORMAL to
 * EXHAUSTED produces three events), and serialised.  The callback must be
 * quick, must not wait for other engine requests and must NOT call
 * dmsfz_engine_read/write/discard/flush on the same engine (the delivery lock
 * is not recursive, so that would deadlock).  The telemetry getters are fine.
 */
typedef void (*dmsfz_overlay_event_fn)(void *context, const dmsfz_overlay_event *event);

typedef enum dmsfz_op_kind {
    DMSFZ_OP_READ = 0,
    DMSFZ_OP_WRITE = 1,
    DMSFZ_OP_FLUSH = 2
} dmsfz_op_kind;

/* Per-request latency hook (requires platform.now_ns).  Called after every
 * read/write/flush, success or failure, with no engine lock held. */
typedef void (*dmsfz_latency_fn)(void *context, dmsfz_op_kind op, uint64_t nanoseconds);

#define DMSFZ_LATENCY_BUCKETS 40u   /* bucket i: [2^i, 2^(i+1)) ns, last is open ended */

typedef struct dmsfz_latency_stats {
    uint64_t count;
    uint64_t total_ns;
    uint64_t max_ns;
    uint64_t buckets[DMSFZ_LATENCY_BUCKETS];
} dmsfz_latency_stats;

typedef struct dmsfz_engine_stats {
    uint64_t reads;               /* completed read requests */
    uint64_t read_bytes;
    uint64_t read_blocks_overlay; /* block fragments served from the overlay */
    uint64_t read_blocks_base;    /* block fragments served from the base */
    uint64_t base_read_ops;       /* base callback invocations (reads + RMW) */
    uint64_t overlay_read_ops;
    uint64_t writes;              /* completed write requests */
    uint64_t write_bytes;
    uint64_t blocks_allocated;    /* blocks newly redirected into the overlay */
    uint64_t blocks_rewritten;    /* already-redirected blocks updated in place */
    uint64_t rmw_ops;             /* partial-block writes (merged with current view) */
    uint64_t cow_copies;          /* of those: blocks copied up from the base */
    uint64_t overlay_write_ops;   /* backend write callback invocations */
    uint64_t discards;
    uint64_t discard_bytes;
    uint64_t blocks_discarded;    /* redirected blocks dropped by discards */
    uint64_t flushes;
    uint64_t rejected_invalid;    /* INVALID_PARAMETER / OUT_OF_RANGE requests */
    uint64_t rejected_full;       /* writes failed with OVERLAY_FULL */
    uint64_t base_read_errors;
    uint64_t overlay_io_errors;
    uint64_t nomem_errors;
    uint64_t flush_errors;
    dmsfz_latency_stats read_latency;
    dmsfz_latency_stats write_latency;
    dmsfz_latency_stats flush_latency;
} dmsfz_engine_stats;

typedef struct dmsfz_overlay_status {
    uint32_t level;               /* dmsfz_overlay_level */
    uint32_t exhausted;           /* 1 iff level == EXHAUSTED */
    uint32_t block_size;
    uint32_t reserved0;
    uint64_t max_blocks;          /* configured capacity (clamped to the volume) */
    uint64_t limit_blocks;        /* current allocation horizon (<= max_blocks) */
    uint64_t used_blocks;
    uint64_t available_blocks;    /* limit_blocks - used_blocks, or 0 */
    uint64_t max_bytes;
    uint64_t used_bytes;
    uint64_t available_bytes;
    uint64_t warning_bytes;
    uint64_t critical_bytes;
    uint64_t map_memory_bytes;    /* block-map + slot-bitmap nonpaged memory */
    uint64_t backend_memory_bytes;
} dmsfz_overlay_status;

/* ------------------------------------------------------------------------ */
/* Engine                                                                    */
/* ------------------------------------------------------------------------ */

typedef struct dmsfz_engine dmsfz_engine;

/* Discard requests are acknowledged but dropped: redirected blocks keep their
 * data.  Default (flag clear) is to drop the overlay copy of every block fully
 * covered by the discard, which then reads as baseline again. */
#define DMSFZ_ENGINE_FLAG_DISCARD_NOOP 0x00000001u

typedef struct dmsfz_engine_config {
    uint32_t struct_size;         /* must be sizeof(dmsfz_engine_config) */
    uint32_t flags;               /* DMSFZ_ENGINE_FLAG_* */

    dmsfz_platform platform;      /* copied */
    dmsfz_base_ops base;          /* copied */
    /* Copied.  On success the engine owns the backend and destroys it in
     * dmsfz_engine_destroy().  On failure the caller still owns it. */
    dmsfz_overlay_backend backend;

    uint64_t volume_size_bytes;   /* > 0, multiple of sector_size, <= DMSFZ_MAX_VOLUME_BYTES */
    uint32_t sector_size;         /* 512 or 4096 */
    uint32_t block_size;          /* 0 = 4096; else power of two in [sector_size, 1 MiB] */
    uint32_t lock_stripes;        /* 0 = 64; else power of two <= 64 */
    uint32_t reserved0;

    /* Overlay limit.  0 = the backend capacity.  Must be >= block_size and
     * <= backend.capacity_bytes.  The effective limit is also clamped to the
     * volume size (an overlay cannot hold more blocks than the volume has). */
    uint64_t overlay_max_bytes;
    /* 0 = 75% / 90% of the effective limit.  warning <= critical <= limit. */
    uint64_t warning_threshold_bytes;
    uint64_t critical_threshold_bytes;

    dmsfz_overlay_event_fn event_fn;   /* optional */
    void *event_context;
    dmsfz_latency_fn latency_fn;       /* optional, needs platform.now_ns */
    void *latency_context;
} dmsfz_engine_config;

/* Fills `config` with zeros and sets struct_size. */
void dmsfz_engine_config_init(dmsfz_engine_config *config);

dmsfz_status dmsfz_engine_create(const dmsfz_engine_config *config, dmsfz_engine **out_engine);

/* Frees everything, including the backend.  The caller guarantees no request
 * is in flight. */
void dmsfz_engine_destroy(dmsfz_engine *engine);

/* Read `length` bytes at `offset` (view = overlay for redirected blocks, base
 * otherwise).  Never allocates, never modifies state. */
dmsfz_status dmsfz_engine_read(dmsfz_engine *engine, uint64_t offset, void *buffer, size_t length);

/* Copy-on-write write.  Returns OVERLAY_FULL when the overlay is exhausted or
 * cannot take the blocks this request needs.  Never touches the base. */
dmsfz_status dmsfz_engine_write(dmsfz_engine *engine, uint64_t offset, const void *buffer, size_t length);

/* Flushes the overlay backend.  Guarantee: every write that completed before
 * this call started is covered when it returns OK.  Never reaches the base. */
dmsfz_status dmsfz_engine_flush(dmsfz_engine *engine);

/* Discard/TRIM.  Never reaches the base.  Always succeeds for valid ranges
 * (it needs no memory and no I/O). */
dmsfz_status dmsfz_engine_discard(dmsfz_engine *engine, uint64_t offset, uint64_t length);

/* Telemetry; safe to call at any time from any thread. */
void dmsfz_engine_get_overlay_status(const dmsfz_engine *engine, dmsfz_overlay_status *out_status);
void dmsfz_engine_get_stats(const dmsfz_engine *engine, dmsfz_engine_stats *out_stats);

/* Diagnostics: 1 if the block containing byte `offset` is redirected into the
 * overlay, 0 if not (or out of range). */
int dmsfz_engine_is_redirected(dmsfz_engine *engine, uint64_t offset);

#ifdef __cplusplus
}
#endif

#endif /* DMSFZ_ENGINE_H */
