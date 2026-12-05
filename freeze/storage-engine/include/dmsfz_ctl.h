/*
 * DMS Freeze persistent control block (dmsfz_ctl).
 *
 * The native engine's tiny persistent protection-state record: the mode for
 * the next boot, thaw restarts remaining, the boot generation and flags.
 *
 * Two 4096-byte slots (A at offset 0, B at offset 4096) on a file-like medium.
 * Each slot holds one 64-byte record protected by CRC32C.  An update writes the
 * slot that is NOT active, flushes, and only then counts as committed; readers
 * take the valid slot with the highest sequence number.  A torn or corrupted
 * write of the inactive slot therefore always leaves the previous committed
 * state readable.  If neither slot is valid the engine fails SAFE: the state is
 * FROZEN (see the design document for why that, and not thawed).
 *
 * The medium MUST lie outside every block range an engine protects: control
 * block writes are the one thing that legitimately reach the physical device
 * and bypass the overlay.
 *
 * Record layout (little endian), total 64 bytes, slot padded to 4096 with zeros:
 *   0x00 u8[8]  magic "DMSFZCTL"
 *   0x08 u32    version (1)
 *   0x0C u32    record size (64)
 *   0x10 u64    sequence (monotonic, first commit is 1)
 *   0x18 u64    generation (boot/session generation)
 *   0x20 u32    mode (1 frozen, 2 thawed, 3 thawed for N restarts)
 *   0x24 u32    thaw restarts remaining
 *   0x28 u32    flags
 *   0x2C u32    reserved (0)
 *   0x30 u64    reserved (0)
 *   0x38 u32    reserved (0)
 *   0x3C u32    CRC32C over bytes [0x00, 0x3C)
 */
#ifndef DMSFZ_CTL_H
#define DMSFZ_CTL_H

#include "dmsfz_types.h"

#ifdef __cplusplus
extern "C" {
#endif

#define DMSFZ_CTL_SLOT_SIZE     4096u
#define DMSFZ_CTL_REGION_SIZE   (2u * DMSFZ_CTL_SLOT_SIZE)
#define DMSFZ_CTL_RECORD_SIZE   64u
#define DMSFZ_CTL_VERSION       1u

typedef enum dmsfz_ctl_mode {
    /* 0 is deliberately invalid: an erased/zeroed slot can never decode. */
    DMSFZ_CTL_MODE_FROZEN = 1,
    DMSFZ_CTL_MODE_THAWED = 2,
    /* Thawed for the next `thaw_restarts_remaining` boots, then frozen. */
    DMSFZ_CTL_MODE_THAWED_RESTARTS = 3
} dmsfz_ctl_mode;

/* Flags are stored and returned verbatim and are not interpreted by the engine.
 * Recommended assignment for the DMS service: */
#define DMSFZ_CTL_FLAG_LOCKED       0x00000001u  /* thawed, interactive use restricted */
#define DMSFZ_CTL_FLAG_MAINTENANCE  0x00000002u  /* engine-tracked maintenance session */
#define DMSFZ_CTL_FLAG_AUDIT_ONLY   0x00000004u
#define DMSFZ_CTL_FLAG_EMERGENCY    0x00000008u  /* emergency recovery was used */

typedef struct dmsfz_ctl_state {
    uint32_t mode;                      /* dmsfz_ctl_mode */
    uint32_t thaw_restarts_remaining;   /* >= 1 for THAWED_RESTARTS, else 0 */
    uint64_t generation;                /* boot/session generation */
    uint32_t flags;
} dmsfz_ctl_state;

typedef enum dmsfz_ctl_slot_status {
    DMSFZ_CTL_SLOT_VALID = 0,
    DMSFZ_CTL_SLOT_READ_ERROR = 1,
    DMSFZ_CTL_SLOT_BAD_MAGIC = 2,       /* includes erased / never written */
    DMSFZ_CTL_SLOT_BAD_CRC = 3,         /* torn or corrupt */
    DMSFZ_CTL_SLOT_BAD_VERSION = 4,     /* valid CRC, unknown version */
    DMSFZ_CTL_SLOT_BAD_FIELDS = 5       /* valid CRC, impossible field values */
} dmsfz_ctl_slot_status;

typedef enum dmsfz_ctl_source {
    DMSFZ_CTL_SOURCE_DEFAULT = 0,       /* no valid slot: fail-safe default */
    DMSFZ_CTL_SOURCE_SLOT_A = 1,
    DMSFZ_CTL_SOURCE_SLOT_B = 2
} dmsfz_ctl_source;

typedef struct dmsfz_ctl_info {
    uint32_t source;                    /* dmsfz_ctl_source */
    uint32_t slot_status[2];            /* dmsfz_ctl_slot_status for A, B */
    uint64_t slot_sequence[2];          /* valid only when the slot is VALID */
    uint64_t sequence;                  /* sequence of the committed state (0 = default) */
} dmsfz_ctl_info;

/* The fail-safe state: FROZEN, no restarts, generation 0, no flags. */
void dmsfz_ctl_default_state(dmsfz_ctl_state *out_state);

/* Record (de)serialisation, exposed for tools and test vectors. */
dmsfz_status dmsfz_ctl_record_encode(const dmsfz_ctl_state *state, uint64_t sequence, uint8_t *out);
/* Returns OK, CORRUPT (bad magic/size/CRC), UNSUPPORTED (unknown version) or
 * INVALID_PARAMETER (valid CRC but impossible field values). */
dmsfz_status dmsfz_ctl_record_decode(const uint8_t *in, dmsfz_ctl_state *out_state, uint64_t *out_sequence);

typedef struct dmsfz_ctl dmsfz_ctl;

/*
 * Reads both slots and selects the committed state.  Always succeeds unless an
 * allocation fails: unreadable or invalid slots are reported in `out_info`
 * (may be NULL), and a medium with no valid slot yields the fail-safe default.
 * The platform's lock functions are used to serialise every ctl operation.
 */
dmsfz_status dmsfz_ctl_open(const dmsfz_platform *platform, const dmsfz_file_ops *file,
                            dmsfz_ctl **out_ctl, dmsfz_ctl_info *out_info);
void dmsfz_ctl_close(dmsfz_ctl *ctl);

/* Re-reads both slots from the medium (use after a failed commit, whose
 * outcome is unknown). */
dmsfz_status dmsfz_ctl_reload(dmsfz_ctl *ctl, dmsfz_ctl_info *out_info);

/* Cached committed state; performs no I/O.  Either pointer may be NULL. */
void dmsfz_ctl_get(dmsfz_ctl *ctl, dmsfz_ctl_state *out_state, dmsfz_ctl_info *out_info);

/*
 * Commits `new_state`: writes the inactive slot with sequence+1, flushes, and
 * only then adopts it.  On any failure the cached state is unchanged and
 * CTL_IO_ERROR is returned; the update may nevertheless have reached the
 * medium, so callers must treat the outcome as unknown and dmsfz_ctl_reload().
 * INVALID_PARAMETER: mode not in {1,2,3}, restarts inconsistent with the mode.
 */
dmsfz_status dmsfz_ctl_commit(dmsfz_ctl *ctl, const dmsfz_ctl_state *new_state);

/* ------------------------------------------------------------------------ */
/* Boot decision                                                             */
/* ------------------------------------------------------------------------ */

typedef enum dmsfz_session_mode {
    DMSFZ_SESSION_FROZEN = 1,   /* protect: create an engine per protected volume */
    DMSFZ_SESSION_THAWED = 2    /* pass writes through; no engine */
} dmsfz_session_mode;

/*
 * Pure function: what a boot does with state `current`.
 *   FROZEN            -> frozen; unchanged
 *   THAWED            -> thawed; unchanged
 *   THAWED_RESTARTS n -> n >= 1: thawed, remaining n-1, mode becomes FROZEN when
 *                        it reaches 0 (boots 1..N after the command are thawed,
 *                        boot N+1 is frozen); n == 0: frozen
 * The generation is incremented on every boot (OVERFLOW if it would wrap).
 */
dmsfz_status dmsfz_ctl_boot_transition(const dmsfz_ctl_state *current,
                                       dmsfz_ctl_state *out_next,
                                       uint32_t *out_session_mode);

typedef struct dmsfz_ctl_boot_result {
    uint32_t session_mode;      /* dmsfz_session_mode this boot must apply */
    uint32_t source;            /* dmsfz_ctl_source of the pre-boot state */
    dmsfz_ctl_state previous;   /* state read at boot */
    dmsfz_ctl_state state;      /* state after the transition (committed when OK is returned) */
} dmsfz_ctl_boot_result;

/*
 * Reads the state, computes the transition and commits it.  Returns OK when
 * the commit succeeded.  If the commit fails (CTL_IO_ERROR) the result is still
 * filled in, with this fail-safe rule: a countdown that could not be persisted
 * is not trusted, so THAWED_RESTARTS degrades to a FROZEN session (it cannot
 * thaw an unbounded number of boots).  FROZEN and THAWED sessions are
 * unaffected because nothing needs counting.  A state read as the default
 * (no valid slot) is a FROZEN session and re-initialises the medium.
 */
dmsfz_status dmsfz_ctl_boot(dmsfz_ctl *ctl, dmsfz_ctl_boot_result *out_result);

#ifdef __cplusplus
}
#endif

#endif /* DMSFZ_CTL_H */
