/*
 * Persistent control block: two CRC-protected slots, update-the-inactive-slot
 * commit protocol, fail-safe (FROZEN) default.  See dmsfz_ctl.h and the design
 * document for the crash analysis.
 *
 * Invariants:
 *   - A commit only ever writes the slot that is not the active one, so the
 *     active (last committed) record is never touched by an update in flight.
 *   - The cached state advances only after write AND flush both succeeded.
 *   - A slot is trusted only if magic, record size, CRC32C, version and field
 *     values all check out.
 */
#include "dmsfz_ctl.h"

#include "dmsfz_crc32c.h"
#include "dmsfz_internal.h"

/* "DMSFZCTL" */
static const uint8_t k_ctl_magic[8] = { 'D', 'M', 'S', 'F', 'Z', 'C', 'T', 'L' };

#define CTL_OFF_MAGIC     0u
#define CTL_OFF_VERSION   8u
#define CTL_OFF_RECSIZE   12u
#define CTL_OFF_SEQUENCE  16u
#define CTL_OFF_GENERATION 24u
#define CTL_OFF_MODE      32u
#define CTL_OFF_RESTARTS  36u
#define CTL_OFF_FLAGS     40u
#define CTL_OFF_CRC       60u

struct dmsfz_ctl {
    dmsfz_platform plat;
    dmsfz_file_ops file;
    void *lock;

    uint32_t source;                 /* dmsfz_ctl_source */
    int active_slot;                 /* -1 when no slot is valid */
    uint64_t sequence;               /* sequence of the committed state */
    dmsfz_ctl_state state;           /* committed state (default when none) */
    uint32_t slot_status[2];
    uint64_t slot_sequence[2];

    uint8_t io[DMSFZ_CTL_SLOT_SIZE]; /* slot image scratch, protected by lock */
};

void dmsfz_ctl_default_state(dmsfz_ctl_state *out_state)
{
    memset(out_state, 0, sizeof(*out_state));
    out_state->mode = DMSFZ_CTL_MODE_FROZEN;
}

static int state_is_valid(const dmsfz_ctl_state *s)
{
    switch (s->mode) {
    case DMSFZ_CTL_MODE_FROZEN:
    case DMSFZ_CTL_MODE_THAWED:
        return s->thaw_restarts_remaining == 0;
    case DMSFZ_CTL_MODE_THAWED_RESTARTS:
        return s->thaw_restarts_remaining >= 1u;
    default:
        return 0;
    }
}

dmsfz_status dmsfz_ctl_record_encode(const dmsfz_ctl_state *state, uint64_t sequence, uint8_t *out)
{
    if (state == NULL || out == NULL || !state_is_valid(state)) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    memset(out, 0, DMSFZ_CTL_RECORD_SIZE);
    memcpy(out + CTL_OFF_MAGIC, k_ctl_magic, sizeof(k_ctl_magic));
    dmsfz_put_le32(out + CTL_OFF_VERSION, DMSFZ_CTL_VERSION);
    dmsfz_put_le32(out + CTL_OFF_RECSIZE, DMSFZ_CTL_RECORD_SIZE);
    dmsfz_put_le64(out + CTL_OFF_SEQUENCE, sequence);
    dmsfz_put_le64(out + CTL_OFF_GENERATION, state->generation);
    dmsfz_put_le32(out + CTL_OFF_MODE, state->mode);
    dmsfz_put_le32(out + CTL_OFF_RESTARTS, state->thaw_restarts_remaining);
    dmsfz_put_le32(out + CTL_OFF_FLAGS, state->flags);
    dmsfz_put_le32(out + CTL_OFF_CRC, dmsfz_crc32c(out, CTL_OFF_CRC));
    return DMSFZ_STATUS_OK;
}

dmsfz_status dmsfz_ctl_record_decode(const uint8_t *in, dmsfz_ctl_state *out_state, uint64_t *out_sequence)
{
    dmsfz_ctl_state s;

    if (in == NULL || out_state == NULL || out_sequence == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    if (memcmp(in + CTL_OFF_MAGIC, k_ctl_magic, sizeof(k_ctl_magic)) != 0 ||
        dmsfz_get_le32(in + CTL_OFF_RECSIZE) != DMSFZ_CTL_RECORD_SIZE ||
        dmsfz_get_le32(in + CTL_OFF_CRC) != dmsfz_crc32c(in, CTL_OFF_CRC)) {
        return DMSFZ_STATUS_CORRUPT;
    }
    if (dmsfz_get_le32(in + CTL_OFF_VERSION) != DMSFZ_CTL_VERSION) {
        return DMSFZ_STATUS_UNSUPPORTED;
    }

    memset(&s, 0, sizeof(s));
    s.mode = dmsfz_get_le32(in + CTL_OFF_MODE);
    s.thaw_restarts_remaining = dmsfz_get_le32(in + CTL_OFF_RESTARTS);
    s.generation = dmsfz_get_le64(in + CTL_OFF_GENERATION);
    s.flags = dmsfz_get_le32(in + CTL_OFF_FLAGS);
    if (!state_is_valid(&s)) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    *out_state = s;
    *out_sequence = dmsfz_get_le64(in + CTL_OFF_SEQUENCE);
    return DMSFZ_STATUS_OK;
}

/* ------------------------------------------------------------------------ */

/* Reads and classifies one slot; fills `state`/`sequence` when VALID. */
static uint32_t read_slot(dmsfz_ctl *c, uint32_t slot, dmsfz_ctl_state *state, uint64_t *sequence)
{
    dmsfz_status st;

    if (c->file.read(c->file.context, (uint64_t)slot * DMSFZ_CTL_SLOT_SIZE, c->io,
                     DMSFZ_CTL_SLOT_SIZE) != DMSFZ_STATUS_OK) {
        return DMSFZ_CTL_SLOT_READ_ERROR;
    }
    st = dmsfz_ctl_record_decode(c->io, state, sequence);
    switch (st) {
    case DMSFZ_STATUS_OK:
        return DMSFZ_CTL_SLOT_VALID;
    case DMSFZ_STATUS_UNSUPPORTED:
        return DMSFZ_CTL_SLOT_BAD_VERSION;
    case DMSFZ_STATUS_INVALID_PARAMETER:
        return DMSFZ_CTL_SLOT_BAD_FIELDS;
    default:
        return memcmp(c->io, k_ctl_magic, sizeof(k_ctl_magic)) != 0 ? DMSFZ_CTL_SLOT_BAD_MAGIC
                                                                      : DMSFZ_CTL_SLOT_BAD_CRC;
    }
}

/* Caller holds c->lock exclusively. */
static void load_locked(dmsfz_ctl *c)
{
    dmsfz_ctl_state st[2];
    uint64_t seq[2] = { 0, 0 };
    uint32_t s;
    int pick = -1;

    memset(st, 0, sizeof(st));
    for (s = 0; s < 2; s++) {
        c->slot_status[s] = read_slot(c, s, &st[s], &seq[s]);
        c->slot_sequence[s] = c->slot_status[s] == DMSFZ_CTL_SLOT_VALID ? seq[s] : 0;
    }

    if (c->slot_status[0] == DMSFZ_CTL_SLOT_VALID && c->slot_status[1] == DMSFZ_CTL_SLOT_VALID) {
        if (seq[0] > seq[1]) {
            pick = 0;
        } else if (seq[1] > seq[0]) {
            pick = 1;
        } else {
            /* Two valid records with the same sequence cannot be produced by
             * the commit protocol.  Prefer the more protective one. */
            if (st[0].mode != st[1].mode && st[1].mode == DMSFZ_CTL_MODE_FROZEN) {
                pick = 1;
            } else {
                pick = 0;
            }
        }
    } else if (c->slot_status[0] == DMSFZ_CTL_SLOT_VALID) {
        pick = 0;
    } else if (c->slot_status[1] == DMSFZ_CTL_SLOT_VALID) {
        pick = 1;
    }

    if (pick < 0) {
        /* Fail safe: nothing trustworthy on the medium means FROZEN. */
        dmsfz_ctl_default_state(&c->state);
        c->active_slot = -1;
        c->sequence = 0;
        c->source = DMSFZ_CTL_SOURCE_DEFAULT;
    } else {
        c->state = st[pick];
        c->active_slot = pick;
        c->sequence = seq[pick];
        c->source = pick == 0 ? DMSFZ_CTL_SOURCE_SLOT_A : DMSFZ_CTL_SOURCE_SLOT_B;
    }
}

static void fill_info(const dmsfz_ctl *c, dmsfz_ctl_info *info)
{
    if (info == NULL) {
        return;
    }
    info->source = c->source;
    info->slot_status[0] = c->slot_status[0];
    info->slot_status[1] = c->slot_status[1];
    info->slot_sequence[0] = c->slot_sequence[0];
    info->slot_sequence[1] = c->slot_sequence[1];
    info->sequence = c->sequence;
}

dmsfz_status dmsfz_ctl_open(const dmsfz_platform *platform, const dmsfz_file_ops *file,
                            dmsfz_ctl **out_ctl, dmsfz_ctl_info *out_info)
{
    dmsfz_ctl *c;

    if (out_ctl == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    *out_ctl = NULL;
    if (!dmsfz_platform_is_valid(platform) || file == NULL || file->read == NULL ||
        file->write == NULL || file->flush == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    c = (dmsfz_ctl *)dmsfz_mem_alloc_zero(platform, sizeof(*c), DMSFZ_TAG_CTL);
    if (c == NULL) {
        return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
    }
    c->plat = *platform;
    c->file = *file;
    c->lock = dmsfz_lock_new(&c->plat, DMSFZ_LOCK_RW);
    if (c->lock == NULL) {
        dmsfz_mem_free(platform, c, sizeof(*c), DMSFZ_TAG_CTL);
        return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
    }

    load_locked(c); /* no other thread can see `c` yet */
    fill_info(c, out_info);
    *out_ctl = c;
    return DMSFZ_STATUS_OK;
}

void dmsfz_ctl_close(dmsfz_ctl *ctl)
{
    dmsfz_platform plat;

    if (ctl == NULL) {
        return;
    }
    plat = ctl->plat;
    dmsfz_lock_delete(&plat, ctl->lock);
    dmsfz_mem_free(&plat, ctl, sizeof(*ctl), DMSFZ_TAG_CTL);
}

dmsfz_status dmsfz_ctl_reload(dmsfz_ctl *ctl, dmsfz_ctl_info *out_info)
{
    if (ctl == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    dmsfz_lock_exclusive(&ctl->plat, ctl->lock);
    load_locked(ctl);
    fill_info(ctl, out_info);
    dmsfz_unlock_exclusive(&ctl->plat, ctl->lock);
    return DMSFZ_STATUS_OK;
}

void dmsfz_ctl_get(dmsfz_ctl *ctl, dmsfz_ctl_state *out_state, dmsfz_ctl_info *out_info)
{
    if (ctl == NULL) {
        return;
    }
    dmsfz_lock_shared(&ctl->plat, ctl->lock);
    if (out_state != NULL) {
        *out_state = ctl->state;
    }
    fill_info(ctl, out_info);
    dmsfz_unlock_shared(&ctl->plat, ctl->lock);
}

/* Caller holds c->lock exclusively. */
static dmsfz_status commit_locked(dmsfz_ctl *c, const dmsfz_ctl_state *new_state)
{
    uint32_t target;
    dmsfz_status st;

    if (!state_is_valid(new_state)) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    if (c->sequence == UINT64_MAX) {
        return DMSFZ_STATUS_OVERFLOW;
    }

    /* Never the active slot: the last committed record stays untouched. */
    target = c->active_slot == 0 ? 1u : 0u;

    memset(c->io, 0, sizeof(c->io));
    st = dmsfz_ctl_record_encode(new_state, c->sequence + 1u, c->io);
    if (st != DMSFZ_STATUS_OK) {
        return st;
    }
    if (c->file.write(c->file.context, (uint64_t)target * DMSFZ_CTL_SLOT_SIZE, c->io,
                      DMSFZ_CTL_SLOT_SIZE) != DMSFZ_STATUS_OK) {
        return DMSFZ_STATUS_CTL_IO_ERROR;
    }
    if (c->file.flush(c->file.context) != DMSFZ_STATUS_OK) {
        return DMSFZ_STATUS_CTL_IO_ERROR;
    }

    /* Committed: write and flush both reached the medium. */
    c->sequence += 1u;
    c->state = *new_state;
    c->active_slot = (int)target;
    c->source = target == 0 ? DMSFZ_CTL_SOURCE_SLOT_A : DMSFZ_CTL_SOURCE_SLOT_B;
    c->slot_status[target] = DMSFZ_CTL_SLOT_VALID;
    c->slot_sequence[target] = c->sequence;
    return DMSFZ_STATUS_OK;
}

dmsfz_status dmsfz_ctl_commit(dmsfz_ctl *ctl, const dmsfz_ctl_state *new_state)
{
    dmsfz_status st;

    if (ctl == NULL || new_state == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    dmsfz_lock_exclusive(&ctl->plat, ctl->lock);
    st = commit_locked(ctl, new_state);
    dmsfz_unlock_exclusive(&ctl->plat, ctl->lock);
    return st;
}

/* ------------------------------------------------------------------------ */

dmsfz_status dmsfz_ctl_boot_transition(const dmsfz_ctl_state *current, dmsfz_ctl_state *out_next,
                                       uint32_t *out_session_mode)
{
    dmsfz_ctl_state next;
    uint32_t session;

    if (current == NULL || out_next == NULL || out_session_mode == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    if (current->generation == UINT64_MAX) {
        return DMSFZ_STATUS_OVERFLOW;
    }

    next = *current;
    next.generation = current->generation + 1u;

    switch (current->mode) {
    case DMSFZ_CTL_MODE_FROZEN:
        session = DMSFZ_SESSION_FROZEN;
        next.thaw_restarts_remaining = 0;
        break;
    case DMSFZ_CTL_MODE_THAWED:
        session = DMSFZ_SESSION_THAWED;
        next.thaw_restarts_remaining = 0;
        break;
    case DMSFZ_CTL_MODE_THAWED_RESTARTS:
        if (current->thaw_restarts_remaining >= 1u) {
            session = DMSFZ_SESSION_THAWED;
            next.thaw_restarts_remaining = current->thaw_restarts_remaining - 1u;
            if (next.thaw_restarts_remaining == 0) {
                next.mode = DMSFZ_CTL_MODE_FROZEN; /* boot N+1 is frozen */
            }
        } else {
            session = DMSFZ_SESSION_FROZEN; /* nothing left to count: protect */
            next.mode = DMSFZ_CTL_MODE_FROZEN;
            next.thaw_restarts_remaining = 0;
        }
        break;
    default:
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    *out_next = next;
    *out_session_mode = session;
    return DMSFZ_STATUS_OK;
}

dmsfz_status dmsfz_ctl_boot(dmsfz_ctl *ctl, dmsfz_ctl_boot_result *out_result)
{
    dmsfz_ctl_state prev;
    dmsfz_ctl_state next;
    uint32_t source;
    uint32_t session = DMSFZ_SESSION_FROZEN;
    dmsfz_status st;
    dmsfz_status commit_st;

    if (ctl == NULL || out_result == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    dmsfz_lock_exclusive(&ctl->plat, ctl->lock);
    prev = ctl->state;
    source = ctl->source;

    memset(out_result, 0, sizeof(*out_result));
    out_result->previous = prev;
    out_result->source = source;

    st = dmsfz_ctl_boot_transition(&prev, &next, &session);
    if (st != DMSFZ_STATUS_OK) {
        /* Cannot even compute a transition (generation exhausted): protect. */
        out_result->session_mode = DMSFZ_SESSION_FROZEN;
        out_result->state = prev;
        dmsfz_unlock_exclusive(&ctl->plat, ctl->lock);
        return st;
    }

    commit_st = commit_locked(ctl, &next);
    if (commit_st == DMSFZ_STATUS_OK) {
        out_result->session_mode = session;
        out_result->state = next;
    } else {
        out_result->state = prev;
        /* A countdown that could not be persisted is not trusted. */
        out_result->session_mode =
            prev.mode == DMSFZ_CTL_MODE_THAWED_RESTARTS ? DMSFZ_SESSION_FROZEN : session;
    }
    dmsfz_unlock_exclusive(&ctl->plat, ctl->lock);
    return commit_st;
}
