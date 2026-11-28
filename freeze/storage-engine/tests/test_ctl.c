/*
 * Control block (dmsfz_ctl) tests, including the power-loss simulation: for
 * EVERY byte offset of a slot write the write is torn (three ways) or the slot
 * is corrupted afterwards, and recovery must yield either the previous or the
 * new committed state, never anything else; with no valid slot the fail-safe
 * default (FROZEN) must come back.
 */
#include <stdlib.h>
#include <string.h>

#include "dmsfz_crc32c.h"
#include "test_platform.h"

#define MEDIUM 8192u
#define SLOT 4096u
#define RECORD 64u

static void hex_decode(const char *hex, uint8_t *out, size_t n)
{
    size_t i;
    for (i = 0; i < n; i++) {
        char tmp[3];
        tmp[0] = hex[i * 2];
        tmp[1] = hex[i * 2 + 1];
        tmp[2] = '\0';
        out[i] = (uint8_t)strtoul(tmp, NULL, 16);
    }
}

static dmsfz_ctl_state make_state(uint32_t i)
{
    dmsfz_ctl_state s;

    memset(&s, 0, sizeof(s));
    switch (i % 3u) {
    case 0:
        s.mode = DMSFZ_CTL_MODE_FROZEN;
        break;
    case 1:
        s.mode = DMSFZ_CTL_MODE_THAWED;
        break;
    default:
        s.mode = DMSFZ_CTL_MODE_THAWED_RESTARTS;
        s.thaw_restarts_remaining = 1u + (i % 7u);
        break;
    }
    s.generation = 1000u + (uint64_t)i * 13u;
    s.flags = 0x100u + i;
    return s;
}

static int state_eq(const dmsfz_ctl_state *a, const dmsfz_ctl_state *b)
{
    return a->mode == b->mode && a->thaw_restarts_remaining == b->thaw_restarts_remaining &&
           a->generation == b->generation && a->flags == b->flags;
}

typedef struct ctl_fx {
    tp_env env;
    tp_memfile mf;
    dmsfz_file_ops ops;
} ctl_fx;

static void fx_init(ctl_fx *f)
{
    tp_env_init(&f->env, 1, 0);
    TF_CHECK(tp_memfile_init(&f->mf, MEDIUM));
    f->ops = tp_memfile_ops(&f->mf);
}

static void fx_done(ctl_fx *f, const char *what)
{
    tp_memfile_destroy(&f->mf);
    TF_CHECK_MSG(tp_env_check_clean(&f->env, what) == 0, "%s: leak or misuse", what);
}

static dmsfz_ctl *fx_open(ctl_fx *f, dmsfz_ctl_info *info)
{
    dmsfz_ctl *c = NULL;
    TF_OK(dmsfz_ctl_open(&f->env.plat, &f->ops, &c, info));
    TF_CHECK(c != NULL);
    return c;
}

static unsigned slot_of_seq(uint64_t seq)
{
    return (unsigned)((seq - 1u) & 1u);
}

/* ---- record format ---------------------------------------------------------- */

static const char k_ctl_record_hex[] =
    "444d53465a43544c010000004000000005000000000000002a00000000000000"
    "03000000020000000300000000000000000000000000000000000000b9920342";

static void ctl_record_vector_and_validation(void)
{
    uint8_t expected[64];
    uint8_t got[64];
    uint8_t bad[64];
    dmsfz_ctl_state s;
    dmsfz_ctl_state d;
    uint64_t seq = 0;
    size_t byte;
    int bit;

    hex_decode(k_ctl_record_hex, expected, 64);
    TF_EQ_U64(dmsfz_crc32c(expected, 60), 0x420392B9u);

    memset(&s, 0, sizeof(s));
    s.mode = DMSFZ_CTL_MODE_THAWED_RESTARTS;
    s.thaw_restarts_remaining = 2;
    s.generation = 42;
    s.flags = DMSFZ_CTL_FLAG_LOCKED | DMSFZ_CTL_FLAG_MAINTENANCE;
    memset(got, 0xEE, sizeof(got));
    TF_OK(dmsfz_ctl_record_encode(&s, 5, got));
    TF_CHECK_MSG(memcmp(got, expected, 64) == 0, "encoded record differs from the documented vector");

    TF_OK(dmsfz_ctl_record_decode(expected, &d, &seq));
    TF_CHECK(state_eq(&s, &d));
    TF_EQ_U64(seq, 5);

    /* The record written by the very first boot of a fresh medium (design document, 5.2). */
    {
        static const char first_boot_hex[] =
            "444d53465a43544c010000004000000001000000000000000100000000000000"
            "0100000000000000000000000000000000000000000000000000000074d9f905";
        uint8_t fb[64];
        dmsfz_ctl_state f;

        hex_decode(first_boot_hex, fb, 64);
        memset(&f, 0, sizeof(f));
        f.mode = DMSFZ_CTL_MODE_FROZEN;
        f.generation = 1;
        TF_OK(dmsfz_ctl_record_encode(&f, 1, got));
        TF_CHECK_MSG(memcmp(got, fb, 64) == 0, "first-boot record differs from the documented vector");
        TF_EQ_U64(dmsfz_crc32c(fb, 60), 0x05F9D974u);
    }

    /* Any single flipped bit anywhere in the 64 bytes is detected. */
    for (byte = 0; byte < 64; byte++) {
        for (bit = 0; bit < 8; bit++) {
            memcpy(bad, expected, 64);
            bad[byte] ^= (uint8_t)(1u << bit);
            TF_STATUS(DMSFZ_STATUS_CORRUPT, dmsfz_ctl_record_decode(bad, &d, &seq));
        }
    }

    /* Valid CRC but unknown version / impossible fields are rejected too. */
    {
        struct {
            uint32_t off;
            uint32_t value;
            dmsfz_status expect;
            const char *what;
        } cases[] = {
            { 8, 2, DMSFZ_STATUS_UNSUPPORTED, "version 2" },
            { 32, 0, DMSFZ_STATUS_INVALID_PARAMETER, "mode 0 (erased)" },
            { 32, 4, DMSFZ_STATUS_INVALID_PARAMETER, "mode 4" },
            { 32, 0xFFFFFFFFu, DMSFZ_STATUS_INVALID_PARAMETER, "mode -1" },
            { 36, 0, DMSFZ_STATUS_INVALID_PARAMETER, "thawed-for-N with N = 0" },
        };
        size_t i;
        for (i = 0; i < sizeof(cases) / sizeof(cases[0]); i++) {
            uint32_t crc;
            memcpy(bad, expected, 64);
            bad[cases[i].off] = (uint8_t)cases[i].value;
            bad[cases[i].off + 1] = (uint8_t)(cases[i].value >> 8);
            bad[cases[i].off + 2] = (uint8_t)(cases[i].value >> 16);
            bad[cases[i].off + 3] = (uint8_t)(cases[i].value >> 24);
            crc = dmsfz_crc32c(bad, 60);
            bad[60] = (uint8_t)crc;
            bad[61] = (uint8_t)(crc >> 8);
            bad[62] = (uint8_t)(crc >> 16);
            bad[63] = (uint8_t)(crc >> 24);
            tf_set_context("%s", cases[i].what);
            TF_STATUS(cases[i].expect, dmsfz_ctl_record_decode(bad, &d, &seq));
        }
        tf_set_context(NULL);
        /* restarts != 0 on a frozen record */
        memcpy(bad, expected, 64);
        bad[32] = 1;
        {
            uint32_t crc = dmsfz_crc32c(bad, 60);
            bad[60] = (uint8_t)crc;
            bad[61] = (uint8_t)(crc >> 8);
            bad[62] = (uint8_t)(crc >> 16);
            bad[63] = (uint8_t)(crc >> 24);
        }
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_record_decode(bad, &d, &seq));
    }

    /* The encoder refuses states it would not accept back. */
    s.mode = 0;
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_record_encode(&s, 1, got));
    s.mode = DMSFZ_CTL_MODE_FROZEN;
    s.thaw_restarts_remaining = 3;
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_record_encode(&s, 1, got));
    s.mode = DMSFZ_CTL_MODE_THAWED_RESTARTS;
    s.thaw_restarts_remaining = 0;
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_record_encode(&s, 1, got));
}

/* ---- basic protocol ------------------------------------------------------------ */

static void ctl_basic_commit_and_ab_alternation(void)
{
    ctl_fx f;
    dmsfz_ctl *c;
    dmsfz_ctl_info info;
    dmsfz_ctl_state st;
    dmsfz_ctl_state want;
    uint32_t i;

    fx_init(&f);
    c = fx_open(&f, &info);
    TF_EQ_U64(info.source, DMSFZ_CTL_SOURCE_DEFAULT);
    TF_EQ_U64(info.sequence, 0);
    TF_EQ_U64(info.slot_status[0], DMSFZ_CTL_SLOT_BAD_MAGIC); /* erased */
    TF_EQ_U64(info.slot_status[1], DMSFZ_CTL_SLOT_BAD_MAGIC);
    dmsfz_ctl_get(c, &st, NULL);
    TF_EQ_U64(st.mode, DMSFZ_CTL_MODE_FROZEN);
    TF_EQ_U64(st.thaw_restarts_remaining, 0);
    TF_EQ_U64(st.generation, 0);
    TF_EQ_U64(st.flags, 0);

    for (i = 1; i <= 60; i++) {
        uint8_t rec[RECORD];
        dmsfz_ctl_state d;
        uint64_t seq;
        LONG64 w0 = f.mf.writes;
        LONG64 fl0 = f.mf.flushes;
        unsigned active;

        tf_set_context("commit #%u", i);
        want = make_state(i);
        TF_OK(dmsfz_ctl_commit(c, &want));
        TF_EQ_U64(f.mf.writes - w0, 1);   /* exactly one slot written ... */
        TF_EQ_U64(f.mf.flushes - fl0, 1); /* ... then flushed */
        dmsfz_ctl_get(c, &st, &info);
        TF_CHECK(state_eq(&st, &want));
        TF_EQ_U64(info.sequence, i);

        /* Alternation: odd sequence numbers in slot A, even in slot B, previous one intact. */
        active = slot_of_seq(i);
        TF_EQ_U64(info.source, active == 0 ? DMSFZ_CTL_SOURCE_SLOT_A : DMSFZ_CTL_SOURCE_SLOT_B);
        memcpy(rec, f.mf.data + active * SLOT, RECORD);
        TF_OK(dmsfz_ctl_record_decode(rec, &d, &seq));
        TF_EQ_U64(seq, i);
        TF_CHECK(state_eq(&d, &want));
        if (i > 1) {
            dmsfz_ctl_state prev = make_state(i - 1);
            memcpy(rec, f.mf.data + (1u - active) * SLOT, RECORD);
            TF_OK(dmsfz_ctl_record_decode(rec, &d, &seq));
            TF_EQ_U64(seq, i - 1u);
            TF_CHECK(state_eq(&d, &prev));
        }
        /* Everything after the 64-byte record in a slot is zero padding. */
        {
            uint32_t k;
            for (k = RECORD; k < SLOT; k++) {
                TF_CHECK(f.mf.data[active * SLOT + k] == 0);
            }
        }
        TF_EQ_U64(f.mf.size, MEDIUM);

        if (i % 7 == 0) { /* "reboot": a fresh instance reads exactly what was committed */
            dmsfz_ctl_close(c);
            c = fx_open(&f, &info);
            dmsfz_ctl_get(c, &st, &info);
            TF_CHECK(state_eq(&st, &want));
            TF_EQ_U64(info.sequence, i);
        }
    }
    tf_set_context(NULL);
    dmsfz_ctl_close(c);
    fx_done(&f, "ctl_basic");
}

/* ---- the power-loss simulation -------------------------------------------------- */

static void check_state_after_recovery(ctl_fx *f, const dmsfz_ctl_state *want, uint64_t want_seq,
                                       const char *what, size_t k)
{
    dmsfz_ctl *c;
    dmsfz_ctl_info info;
    dmsfz_ctl_state got;

    c = fx_open(f, &info);
    dmsfz_ctl_get(c, &got, &info);
    if (!state_eq(&got, want) || info.sequence != want_seq) {
        tf_fail(__FILE__, __LINE__,
                "%s at byte %zu: recovered mode=%u restarts=%u gen=%llu flags=0x%x seq=%llu; expected mode=%u "
                "restarts=%u gen=%llu flags=0x%x seq=%llu",
                what, k, got.mode, got.thaw_restarts_remaining, (unsigned long long)got.generation, got.flags,
                (unsigned long long)info.sequence, want->mode, want->thaw_restarts_remaining,
                (unsigned long long)want->generation, want->flags, (unsigned long long)want_seq);
    }
    /* Never anything but the fail-safe default or a committed state, and the medium keeps working. */
    {
        dmsfz_ctl_state next = make_state(900);
        dmsfz_ctl_state after;
        TF_OK(dmsfz_ctl_commit(c, &next));
        dmsfz_ctl_close(c);
        c = fx_open(f, &info);
        dmsfz_ctl_get(c, &after, &info);
        TF_CHECK(state_eq(&after, &next));
        TF_EQ_U64(info.sequence, want_seq + 1u);
    }
    dmsfz_ctl_close(c);
}

static void ctl_torn_write_every_offset(void)
{
    static const uint32_t histories[] = { 0, 1, 2, 3, 10 };
    static const int fills[] = { -1, 0x00, 0xFF }; /* what the unwritten rest of the slot holds */
    ctl_fx f;
    size_t hi;
    size_t fi;
    size_t k;
    uint64_t cases = 0;
    uint8_t *snap = (uint8_t *)malloc(MEDIUM);

    TF_CHECK(snap != NULL);
    fx_init(&f);
    for (hi = 0; hi < sizeof(histories) / sizeof(histories[0]); hi++) {
        uint32_t h = histories[hi];
        dmsfz_ctl_state old_state;
        dmsfz_ctl_state new_state = make_state(h + 1u);
        uint32_t i;

        /* Build the history: h committed states. */
        memset(f.mf.data, 0, MEDIUM);
        {
            dmsfz_ctl *c = fx_open(&f, NULL);
            for (i = 1; i <= h; i++) {
                dmsfz_ctl_state s = make_state(i);
                TF_OK(dmsfz_ctl_commit(c, &s));
            }
            dmsfz_ctl_close(c);
        }
        memcpy(snap, f.mf.data, MEDIUM);
        if (h == 0) {
            dmsfz_ctl_default_state(&old_state);
        } else {
            old_state = make_state(h);
        }

        for (fi = 0; fi < sizeof(fills) / sizeof(fills[0]); fi++) {
            for (k = 0; k <= SLOT; k++) {
                dmsfz_ctl *c;
                dmsfz_ctl_state cached;
                dmsfz_status st;

                memcpy(f.mf.data, snap, MEDIUM);
                f.mf.size = MEDIUM;
                tp_memfile_clear_faults(&f.mf);
                c = fx_open(&f, NULL);
                tp_memfile_tear_write_in(&f.mf, 1, k, fills[fi]);
                st = dmsfz_ctl_commit(c, &new_state);
                if (k >= SLOT) {
                    TF_STATUS(DMSFZ_STATUS_OK, st); /* nothing torn: a normal commit */
                } else {
                    TF_STATUS(DMSFZ_STATUS_CTL_IO_ERROR, st);
                    /* A failed commit never advances the in-memory state. */
                    dmsfz_ctl_get(c, &cached, NULL);
                    TF_CHECK(state_eq(&cached, &old_state));
                }
                dmsfz_ctl_close(c);
                tp_memfile_clear_faults(&f.mf);

                /* Power comes back: a fresh instance must see old or new, nothing else.  The
                 * 64-byte record is the only part covered by the CRC, so the new state is
                 * visible exactly when all of it reached the medium. */
                if (k >= RECORD) {
                    check_state_after_recovery(&f, &new_state, h + 1u, "torn write (new state expected)", k);
                } else {
                    check_state_after_recovery(&f, &old_state, h, "torn write (old state expected)", k);
                }
                cases++;
            }
        }
    }
    tf_note("%llu torn-write cases (5 histories x 3 fill patterns x 4097 offsets)", (unsigned long long)cases);
    free(snap);
    fx_done(&f, "ctl_torn_write");
}

static void ctl_corruption_every_offset(void)
{
    static const uint32_t histories[] = { 0, 1, 2, 5 };
    ctl_fx f;
    size_t hi;
    size_t k;
    uint8_t *snap = (uint8_t *)malloc(MEDIUM);

    TF_CHECK(snap != NULL);
    fx_init(&f);
    for (hi = 0; hi < sizeof(histories) / sizeof(histories[0]); hi++) {
        uint32_t h = histories[hi];
        dmsfz_ctl_state old_state;
        dmsfz_ctl_state new_state = make_state(h + 1u);
        uint32_t i;
        unsigned new_slot = slot_of_seq(h + 1u);
        unsigned old_slot = 1u - new_slot;

        memset(f.mf.data, 0, MEDIUM);
        {
            dmsfz_ctl *c = fx_open(&f, NULL);
            for (i = 1; i <= h + 1u; i++) {
                dmsfz_ctl_state s = make_state(i);
                TF_OK(dmsfz_ctl_commit(c, &s));
            }
            dmsfz_ctl_close(c);
        }
        memcpy(snap, f.mf.data, MEDIUM);
        if (h == 0) {
            dmsfz_ctl_default_state(&old_state);
        } else {
            old_state = make_state(h);
        }

        for (k = 0; k < SLOT; k++) {
            /* (a) damage the NEW slot after a complete commit: only the CRC-covered record matters. */
            memcpy(f.mf.data, snap, MEDIUM);
            f.mf.data[new_slot * SLOT + k] ^= 0xFF;
            if (k < RECORD) {
                check_state_after_recovery(&f, &old_state, h, "corrupted newest slot", k);
            } else {
                check_state_after_recovery(&f, &new_state, h + 1u, "padding of newest slot corrupted", k);
            }

            /* (b) damage the OLD slot: the newest committed state is unaffected. */
            memcpy(f.mf.data, snap, MEDIUM);
            f.mf.data[old_slot * SLOT + k] ^= 0xFF;
            check_state_after_recovery(&f, &new_state, h + 1u, "corrupted older slot", k);

            /* (c) both slots damaged inside their records: nothing trustworthy is left. */
            if (k < RECORD) {
                dmsfz_ctl *c;
                dmsfz_ctl_info info;
                dmsfz_ctl_state got;

                memcpy(f.mf.data, snap, MEDIUM);
                f.mf.data[new_slot * SLOT + k] ^= 0x01;
                f.mf.data[old_slot * SLOT + (k + 17u) % RECORD] ^= 0x80;
                c = fx_open(&f, &info);
                dmsfz_ctl_get(c, &got, &info);
                TF_EQ_U64(info.source, DMSFZ_CTL_SOURCE_DEFAULT);
                TF_EQ_U64(got.mode, DMSFZ_CTL_MODE_FROZEN);
                TF_EQ_U64(got.thaw_restarts_remaining, 0);
                dmsfz_ctl_close(c);
            }
        }
    }
    free(snap);
    fx_done(&f, "ctl_corruption");
}

/* ---- fail-safe default ------------------------------------------------------------ */

static void expect_failsafe(ctl_fx *f, const char *what)
{
    dmsfz_ctl *c;
    dmsfz_ctl_info info;
    dmsfz_ctl_state st;
    dmsfz_ctl_boot_result br;

    tf_set_context("%s", what);
    c = fx_open(f, &info);
    TF_EQ_U64(info.source, DMSFZ_CTL_SOURCE_DEFAULT);
    TF_EQ_U64(info.sequence, 0);
    dmsfz_ctl_get(c, &st, NULL);
    TF_EQ_U64(st.mode, DMSFZ_CTL_MODE_FROZEN);
    TF_EQ_U64(st.thaw_restarts_remaining, 0);
    TF_EQ_U64(st.generation, 0);
    TF_EQ_U64(st.flags, 0);
    /* A boot on top of it is a FROZEN session, never thawed. */
    TF_OK(dmsfz_ctl_boot(c, &br));
    TF_EQ_U64(br.session_mode, DMSFZ_SESSION_FROZEN);
    TF_EQ_U64(br.source, DMSFZ_CTL_SOURCE_DEFAULT);
    /* ... and it repairs the medium: the next read finds a valid FROZEN record. */
    dmsfz_ctl_close(c);
    c = fx_open(f, &info);
    dmsfz_ctl_get(c, &st, &info);
    TF_EQ_U64(info.sequence, 1);
    TF_EQ_U64(st.mode, DMSFZ_CTL_MODE_FROZEN);
    TF_EQ_U64(st.generation, 1);
    dmsfz_ctl_close(c);
    tf_set_context(NULL);
}

static void ctl_both_invalid_fails_safe(void)
{
    ctl_fx f;
    tf_rng rng;
    uint8_t rec[RECORD];
    dmsfz_ctl_state thawed;
    uint32_t round;

    fx_init(&f);
    tf_rng_seed(&rng, tf_derive_seed(0xC100));
    memset(&thawed, 0, sizeof(thawed));
    thawed.mode = DMSFZ_CTL_MODE_THAWED; /* what a corrupted medium must NOT be read as */
    thawed.generation = 99;

    /* never written */
    memset(f.mf.data, 0, MEDIUM);
    expect_failsafe(&f, "blank medium");

    /* random garbage in both slots */
    for (round = 0; round < 20; round++) {
        tf_rng_fill(&rng, f.mf.data, MEDIUM);
        expect_failsafe(&f, "random garbage");
    }

    /* both slots hold a record with a broken CRC */
    TF_OK(dmsfz_ctl_record_encode(&thawed, 7, rec));
    memset(f.mf.data, 0, MEDIUM);
    memcpy(f.mf.data, rec, RECORD);
    memcpy(f.mf.data + SLOT, rec, RECORD);
    f.mf.data[10] ^= 1;
    f.mf.data[SLOT + 20] ^= 1;
    expect_failsafe(&f, "both CRCs broken");

    /* valid CRC, unknown version */
    TF_OK(dmsfz_ctl_record_encode(&thawed, 7, rec));
    rec[8] = 9;
    {
        uint32_t crc = dmsfz_crc32c(rec, 60);
        rec[60] = (uint8_t)crc;
        rec[61] = (uint8_t)(crc >> 8);
        rec[62] = (uint8_t)(crc >> 16);
        rec[63] = (uint8_t)(crc >> 24);
    }
    memset(f.mf.data, 0, MEDIUM);
    memcpy(f.mf.data, rec, RECORD);
    memcpy(f.mf.data + SLOT, rec, RECORD);
    expect_failsafe(&f, "unknown versions");

    /* valid CRC, impossible field values (mode 0 = what an erased flash would decode to) */
    TF_OK(dmsfz_ctl_record_encode(&thawed, 7, rec));
    rec[32] = 0;
    {
        uint32_t crc = dmsfz_crc32c(rec, 60);
        rec[60] = (uint8_t)crc;
        rec[61] = (uint8_t)(crc >> 8);
        rec[62] = (uint8_t)(crc >> 16);
        rec[63] = (uint8_t)(crc >> 24);
    }
    memset(f.mf.data, 0, MEDIUM);
    memcpy(f.mf.data, rec, RECORD);
    memcpy(f.mf.data + SLOT, rec, RECORD);
    expect_failsafe(&f, "impossible fields");

    /* medium too short / unreadable */
    f.mf.size = 100;
    expect_failsafe(&f, "medium shorter than the control region");
    f.mf.size = 0;
    expect_failsafe(&f, "empty medium");
    f.mf.size = MEDIUM;
    memset(f.mf.data, 0, MEDIUM);
    f.mf.fail_all_reads = 1;
    {
        dmsfz_ctl *c;
        dmsfz_ctl_info info;
        c = fx_open(&f, &info);
        TF_EQ_U64(info.source, DMSFZ_CTL_SOURCE_DEFAULT);
        TF_EQ_U64(info.slot_status[0], DMSFZ_CTL_SLOT_READ_ERROR);
        TF_EQ_U64(info.slot_status[1], DMSFZ_CTL_SLOT_READ_ERROR);
        dmsfz_ctl_close(c);
    }
    f.mf.fail_all_reads = 0;
    fx_done(&f, "ctl_both_invalid");
}

/* ---- commit failures, overflow, ties, boot -------------------------------------------- */

static void ctl_commit_failure_semantics(void)
{
    ctl_fx f;
    dmsfz_ctl *c;
    dmsfz_ctl_info info;
    dmsfz_ctl_state st;
    dmsfz_ctl_state s1 = make_state(1);
    dmsfz_ctl_state s2 = make_state(2);
    dmsfz_ctl_state s3 = make_state(3);
    dmsfz_ctl_state bad;
    LONG64 w0;

    fx_init(&f);
    c = fx_open(&f, NULL);
    TF_OK(dmsfz_ctl_commit(c, &s1));

    /* write fails: nothing changes anywhere */
    tp_memfile_fail_write_in(&f.mf, 1);
    TF_STATUS(DMSFZ_STATUS_CTL_IO_ERROR, dmsfz_ctl_commit(c, &s2));
    dmsfz_ctl_get(c, &st, &info);
    TF_CHECK(state_eq(&st, &s1));
    TF_EQ_U64(info.sequence, 1);
    TF_OK(dmsfz_ctl_reload(c, &info));
    dmsfz_ctl_get(c, &st, &info);
    TF_CHECK(state_eq(&st, &s1));
    TF_EQ_U64(info.sequence, 1);

    /* flush fails: the write DID reach the medium, so the outcome is unknown ... */
    tp_memfile_clear_faults(&f.mf);
    f.mf.fail_flush_at = f.mf.flushes + 1;
    TF_STATUS(DMSFZ_STATUS_CTL_IO_ERROR, dmsfz_ctl_commit(c, &s2));
    dmsfz_ctl_get(c, &st, &info);
    TF_CHECK(state_eq(&st, &s1)); /* ... the cached (committed) view did not move ... */
    TF_EQ_U64(info.sequence, 1);
    tp_memfile_clear_faults(&f.mf);
    TF_OK(dmsfz_ctl_reload(c, &info)); /* ... and a reload reveals what the medium holds */
    dmsfz_ctl_get(c, &st, &info);
    TF_CHECK(state_eq(&st, &s2));
    TF_EQ_U64(info.sequence, 2);

    /* retry after failure writes the correct slot with the next sequence number */
    TF_OK(dmsfz_ctl_commit(c, &s3));
    dmsfz_ctl_close(c);
    c = fx_open(&f, &info);
    dmsfz_ctl_get(c, &st, &info);
    TF_CHECK(state_eq(&st, &s3));
    TF_EQ_U64(info.sequence, 3);

    /* invalid input performs no I/O at all */
    w0 = f.mf.writes;
    memset(&bad, 0, sizeof(bad));
    bad.mode = 7;
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_commit(c, &bad));
    bad.mode = DMSFZ_CTL_MODE_THAWED;
    bad.thaw_restarts_remaining = 2;
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_commit(c, &bad));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_commit(c, NULL));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_commit(NULL, &s1));
    TF_EQ_U64(f.mf.writes, w0);
    dmsfz_ctl_close(c);

    /* sequence number exhaustion is reported, not wrapped */
    {
        uint8_t rec[RECORD];
        TF_OK(dmsfz_ctl_record_encode(&s1, UINT64_MAX, rec));
        memset(f.mf.data, 0, MEDIUM);
        memcpy(f.mf.data, rec, RECORD);
        c = fx_open(&f, &info);
        TF_EQ_U64(info.sequence, UINT64_MAX);
        TF_STATUS(DMSFZ_STATUS_OVERFLOW, dmsfz_ctl_commit(c, &s2));
        dmsfz_ctl_close(c);
    }
    fx_done(&f, "ctl_commit_failure");
}

static void ctl_equal_sequence_tie_prefers_frozen(void)
{
    ctl_fx f;
    dmsfz_ctl *c;
    dmsfz_ctl_info info;
    dmsfz_ctl_state st;
    dmsfz_ctl_state a;
    dmsfz_ctl_state b;
    uint8_t rec[RECORD];

    fx_init(&f);
    memset(&a, 0, sizeof(a));
    memset(&b, 0, sizeof(b));

    /* A = thawed, B = frozen, same sequence: the more protective one wins. */
    a.mode = DMSFZ_CTL_MODE_THAWED;
    a.generation = 5;
    b.mode = DMSFZ_CTL_MODE_FROZEN;
    b.generation = 6;
    memset(f.mf.data, 0, MEDIUM);
    TF_OK(dmsfz_ctl_record_encode(&a, 9, rec));
    memcpy(f.mf.data, rec, RECORD);
    TF_OK(dmsfz_ctl_record_encode(&b, 9, rec));
    memcpy(f.mf.data + SLOT, rec, RECORD);
    c = fx_open(&f, &info);
    dmsfz_ctl_get(c, &st, &info);
    TF_EQ_U64(st.mode, DMSFZ_CTL_MODE_FROZEN);
    TF_EQ_U64(info.source, DMSFZ_CTL_SOURCE_SLOT_B);
    dmsfz_ctl_close(c);

    /* A = frozen, B = thawed: A. */
    memset(f.mf.data, 0, MEDIUM);
    TF_OK(dmsfz_ctl_record_encode(&b, 9, rec));
    memcpy(f.mf.data, rec, RECORD);
    TF_OK(dmsfz_ctl_record_encode(&a, 9, rec));
    memcpy(f.mf.data + SLOT, rec, RECORD);
    c = fx_open(&f, &info);
    dmsfz_ctl_get(c, &st, &info);
    TF_EQ_U64(st.mode, DMSFZ_CTL_MODE_FROZEN);
    TF_EQ_U64(info.source, DMSFZ_CTL_SOURCE_SLOT_A);
    dmsfz_ctl_close(c);

    /* Different sequences: the higher one wins whatever the modes. */
    memset(f.mf.data, 0, MEDIUM);
    TF_OK(dmsfz_ctl_record_encode(&b, 4, rec));
    memcpy(f.mf.data, rec, RECORD);
    TF_OK(dmsfz_ctl_record_encode(&a, 5, rec));
    memcpy(f.mf.data + SLOT, rec, RECORD);
    c = fx_open(&f, &info);
    dmsfz_ctl_get(c, &st, &info);
    TF_EQ_U64(st.mode, DMSFZ_CTL_MODE_THAWED);
    TF_EQ_U64(info.sequence, 5);
    dmsfz_ctl_close(c);

    /* A fresh slot with a lower sequence than the survivor never wins. */
    memset(f.mf.data, 0, MEDIUM);
    TF_OK(dmsfz_ctl_record_encode(&a, UINT64_MAX - 1u, rec));
    memcpy(f.mf.data + SLOT, rec, RECORD);
    TF_OK(dmsfz_ctl_record_encode(&b, 1, rec));
    memcpy(f.mf.data, rec, RECORD);
    c = fx_open(&f, &info);
    dmsfz_ctl_get(c, &st, &info);
    TF_EQ_U64(info.sequence, UINT64_MAX - 1u);
    dmsfz_ctl_close(c);
    fx_done(&f, "ctl_tie");
}

static void ctl_open_io_errors(void)
{
    ctl_fx f;
    dmsfz_ctl *c;
    dmsfz_ctl_info info;
    dmsfz_ctl_state st;
    dmsfz_ctl_state s1 = make_state(1);
    dmsfz_ctl_state s2 = make_state(2);

    fx_init(&f);
    c = fx_open(&f, NULL);
    TF_OK(dmsfz_ctl_commit(c, &s1)); /* seq 1 -> slot A */
    TF_OK(dmsfz_ctl_commit(c, &s2)); /* seq 2 -> slot B */
    dmsfz_ctl_close(c);

    /* Slot A unreadable: B is used. */
    f.mf.fail_read_at = f.mf.reads + 1;
    c = fx_open(&f, &info);
    TF_EQ_U64(info.slot_status[0], DMSFZ_CTL_SLOT_READ_ERROR);
    TF_EQ_U64(info.slot_status[1], DMSFZ_CTL_SLOT_VALID);
    dmsfz_ctl_get(c, &st, NULL);
    TF_CHECK(state_eq(&st, &s2));
    dmsfz_ctl_close(c);

    /* Slot B (the newest) unreadable: the older committed state is returned.  This is the
     * documented limitation of an A/B scheme: it cannot tell "newest slot unreadable" from
     * "newest write never happened". */
    f.mf.fail_read_at = f.mf.reads + 2;
    c = fx_open(&f, &info);
    TF_EQ_U64(info.slot_status[1], DMSFZ_CTL_SLOT_READ_ERROR);
    dmsfz_ctl_get(c, &st, &info);
    TF_CHECK(state_eq(&st, &s1));
    TF_EQ_U64(info.sequence, 1);
    dmsfz_ctl_close(c);
    tp_memfile_clear_faults(&f.mf);

    /* NULL / bad arguments. */
    {
        dmsfz_ctl *none = NULL;
        dmsfz_file_ops bad = f.ops;
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_open(&f.env.plat, &f.ops, NULL, NULL));
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_open(NULL, &f.ops, &none, NULL));
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_open(&f.env.plat, NULL, &none, NULL));
        bad.flush = NULL;
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_open(&f.env.plat, &bad, &none, NULL));
        TF_CHECK(none == NULL);
        dmsfz_ctl_close(NULL); /* no-op */
    }
    fx_done(&f, "ctl_open_io_errors");
}

static void ctl_allocation_failures(void)
{
    LONG64 k;

    for (k = 1; k <= 3; k++) {
        ctl_fx f;
        dmsfz_ctl *c = NULL;
        dmsfz_status st;

        fx_init(&f);
        f.env.fail_at = k; /* 1: the control object, 2: its lock */
        st = dmsfz_ctl_open(&f.env.plat, &f.ops, &c, NULL);
        tp_env_clear_faults(&f.env);
        if (k <= 2) {
            TF_STATUS(DMSFZ_STATUS_INSUFFICIENT_RESOURCES, st);
            TF_CHECK(c == NULL);
        } else {
            TF_OK(st); /* a ctl performs no allocation after open */
            {
                dmsfz_ctl_state s = make_state(1);
                f.env.fail_from = 1;
                TF_OK(dmsfz_ctl_commit(c, &s)); /* ... so it keeps working under total memory failure */
                TF_OK(dmsfz_ctl_reload(c, NULL));
                f.env.fail_from = 0;
            }
            dmsfz_ctl_close(c);
        }
        fx_done(&f, "ctl_alloc");
    }
}

/* ---- boot decision -------------------------------------------------------------------- */

static void ctl_boot_transition_table(void)
{
    dmsfz_ctl_state cur;
    dmsfz_ctl_state next;
    uint32_t mode = 0;
    uint32_t n;
    uint32_t boot;

    /* FROZEN and THAWED never change, except for the generation. */
    memset(&cur, 0, sizeof(cur));
    cur.mode = DMSFZ_CTL_MODE_FROZEN;
    cur.generation = 10;
    cur.flags = 0x55;
    TF_OK(dmsfz_ctl_boot_transition(&cur, &next, &mode));
    TF_EQ_U64(mode, DMSFZ_SESSION_FROZEN);
    TF_EQ_U64(next.mode, DMSFZ_CTL_MODE_FROZEN);
    TF_EQ_U64(next.generation, 11);
    TF_EQ_U64(next.flags, 0x55);
    cur.mode = DMSFZ_CTL_MODE_THAWED;
    TF_OK(dmsfz_ctl_boot_transition(&cur, &next, &mode));
    TF_EQ_U64(mode, DMSFZ_SESSION_THAWED);
    TF_EQ_U64(next.mode, DMSFZ_CTL_MODE_THAWED);

    /* Thawed for N restarts: boots 1..N thawed, boot N+1 frozen (integration contract 1.4). */
    for (n = 1; n <= 12; n++) {
        memset(&cur, 0, sizeof(cur));
        cur.mode = DMSFZ_CTL_MODE_THAWED_RESTARTS;
        cur.thaw_restarts_remaining = n;
        cur.generation = 100;
        for (boot = 1; boot <= n + 3u; boot++) {
            TF_OK(dmsfz_ctl_boot_transition(&cur, &next, &mode));
            TF_CHECK_MSG(mode == (uint32_t)(boot <= n ? DMSFZ_SESSION_THAWED : DMSFZ_SESSION_FROZEN),
                         "N=%u boot %u: wrong session mode %u", n, boot, mode);
            TF_EQ_U64(next.generation, 100u + boot);
            if (boot < n) {
                TF_EQ_U64(next.mode, DMSFZ_CTL_MODE_THAWED_RESTARTS);
                TF_EQ_U64(next.thaw_restarts_remaining, n - boot);
            } else {
                TF_EQ_U64(next.mode, DMSFZ_CTL_MODE_FROZEN); /* set during boot N: boot N+1 is frozen */
                TF_EQ_U64(next.thaw_restarts_remaining, 0);
            }
            cur = next;
        }
    }

    /* A zero counter in the restarts mode is not trusted. */
    memset(&cur, 0, sizeof(cur));
    cur.mode = DMSFZ_CTL_MODE_THAWED_RESTARTS;
    TF_OK(dmsfz_ctl_boot_transition(&cur, &next, &mode));
    TF_EQ_U64(mode, DMSFZ_SESSION_FROZEN);
    TF_EQ_U64(next.mode, DMSFZ_CTL_MODE_FROZEN);

    /* Invalid input and generation exhaustion. */
    cur.mode = 9;
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_boot_transition(&cur, &next, &mode));
    cur.mode = DMSFZ_CTL_MODE_THAWED;
    cur.generation = UINT64_MAX;
    TF_STATUS(DMSFZ_STATUS_OVERFLOW, dmsfz_ctl_boot_transition(&cur, &next, &mode));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_boot_transition(NULL, &next, &mode));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_boot_transition(&cur, NULL, &mode));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_ctl_boot_transition(&cur, &next, NULL));
}

static void ctl_boot_sequence_on_medium(void)
{
    ctl_fx f;
    dmsfz_ctl *c;
    dmsfz_ctl_info info;
    dmsfz_ctl_state s;
    dmsfz_ctl_boot_result br;
    uint32_t boot;
    static const uint32_t expect_thawed[] = { 1, 1, 1, 0, 0, 0 };

    fx_init(&f);
    c = fx_open(&f, NULL);
    memset(&s, 0, sizeof(s));
    s.mode = DMSFZ_CTL_MODE_THAWED_RESTARTS;
    s.thaw_restarts_remaining = 3;
    s.generation = 10;
    s.flags = 0x5;
    TF_OK(dmsfz_ctl_commit(c, &s));
    dmsfz_ctl_close(c);

    for (boot = 1; boot <= 6; boot++) {
        /* every boot is a new process: open, decide, commit, close */
        c = fx_open(&f, &info);
        TF_OK(dmsfz_ctl_boot(c, &br));
        TF_CHECK_MSG((br.session_mode == (uint32_t)DMSFZ_SESSION_THAWED) == (expect_thawed[boot - 1] != 0),
                     "boot %u: session mode %u", boot, br.session_mode);
        TF_EQ_U64(br.state.generation, 10u + boot);
        TF_EQ_U64(br.state.flags, 0x5);
        TF_EQ_U64(br.source, boot == 1 ? DMSFZ_CTL_SOURCE_SLOT_A : br.source);
        dmsfz_ctl_close(c);

        c = fx_open(&f, &info); /* what a later reader of the medium sees */
        dmsfz_ctl_get(c, &s, &info);
        TF_EQ_U64(s.generation, 10u + boot);
        TF_EQ_U64(info.sequence, 1u + boot);
        dmsfz_ctl_close(c);
    }

    /* A countdown that cannot be persisted must not thaw; FROZEN and THAWED are unaffected. */
    {
        dmsfz_ctl_state st;
        memset(&st, 0, sizeof(st));
        st.mode = DMSFZ_CTL_MODE_THAWED_RESTARTS;
        st.thaw_restarts_remaining = 2;
        c = fx_open(&f, NULL);
        TF_OK(dmsfz_ctl_commit(c, &st));
        f.mf.fail_all_writes = 1;
        TF_STATUS(DMSFZ_STATUS_CTL_IO_ERROR, dmsfz_ctl_boot(c, &br));
        TF_EQ_U64(br.session_mode, DMSFZ_SESSION_FROZEN);
        TF_EQ_U64(br.state.mode, DMSFZ_CTL_MODE_THAWED_RESTARTS); /* the persisted state did not change */
        TF_EQ_U64(br.state.thaw_restarts_remaining, 2);
        f.mf.fail_all_writes = 0;

        st.mode = DMSFZ_CTL_MODE_THAWED;
        st.thaw_restarts_remaining = 0;
        TF_OK(dmsfz_ctl_commit(c, &st));
        f.mf.fail_all_writes = 1;
        TF_STATUS(DMSFZ_STATUS_CTL_IO_ERROR, dmsfz_ctl_boot(c, &br));
        TF_EQ_U64(br.session_mode, DMSFZ_SESSION_THAWED); /* nothing to count: the committed state decides */
        f.mf.fail_all_writes = 0;

        st.mode = DMSFZ_CTL_MODE_FROZEN;
        TF_OK(dmsfz_ctl_commit(c, &st));
        f.mf.fail_all_writes = 1;
        TF_STATUS(DMSFZ_STATUS_CTL_IO_ERROR, dmsfz_ctl_boot(c, &br));
        TF_EQ_U64(br.session_mode, DMSFZ_SESSION_FROZEN);
        f.mf.fail_all_writes = 0;
        dmsfz_ctl_close(c);
    }

    /* Generation exhaustion: report it and protect. */
    {
        uint8_t rec[RECORD];
        dmsfz_ctl_state st;
        memset(&st, 0, sizeof(st));
        st.mode = DMSFZ_CTL_MODE_THAWED;
        st.generation = UINT64_MAX;
        TF_OK(dmsfz_ctl_record_encode(&st, 3, rec));
        memset(f.mf.data, 0, MEDIUM);
        memcpy(f.mf.data, rec, RECORD);
        c = fx_open(&f, NULL);
        TF_STATUS(DMSFZ_STATUS_OVERFLOW, dmsfz_ctl_boot(c, &br));
        TF_EQ_U64(br.session_mode, DMSFZ_SESSION_FROZEN);
        dmsfz_ctl_close(c);
    }
    fx_done(&f, "ctl_boot_sequence");
}

/* ---- concurrency ------------------------------------------------------------------------ */

typedef struct ctl_thread {
    dmsfz_ctl *c;
    int id;
    int commits;
    volatile LONG *stop;
} ctl_thread;

static dmsfz_ctl_state coherent_state(uint32_t id, uint32_t i)
{
    dmsfz_ctl_state s;
    memset(&s, 0, sizeof(s));
    s.generation = (uint64_t)id * 1000000u + i;
    s.mode = 1u + (i % 3u);
    s.thaw_restarts_remaining = s.mode == DMSFZ_CTL_MODE_THAWED_RESTARTS ? 1u + (i % 5u) : 0u;
    s.flags = (uint32_t)(s.generation * 2654435761u);
    return s;
}

static int coherent(const dmsfz_ctl_state *s)
{
    uint32_t i = (uint32_t)(s->generation % 1000000u);
    dmsfz_ctl_state e = coherent_state((uint32_t)(s->generation / 1000000u), i);
    return state_eq(s, &e);
}

static unsigned __stdcall ctl_committer(void *arg)
{
    ctl_thread *t = (ctl_thread *)arg;
    int i;

    for (i = 0; i < t->commits; i++) {
        dmsfz_ctl_state s = coherent_state((uint32_t)t->id, (uint32_t)i);
        dmsfz_status st = dmsfz_ctl_commit(t->c, &s);
        if (st != DMSFZ_STATUS_OK) {
            tf_thread_fail(__FILE__, __LINE__, "commit failed: %s", dmsfz_status_string(st));
            break;
        }
    }
    return 0;
}

static unsigned __stdcall ctl_getter(void *arg)
{
    ctl_thread *t = (ctl_thread *)arg;

    while (*t->stop == 0) {
        dmsfz_ctl_state s;
        dmsfz_ctl_info info;
        dmsfz_ctl_get(t->c, &s, &info);
        if (info.sequence != 0 && !coherent(&s)) {
            tf_thread_fail(__FILE__, __LINE__, "torn control state observed (gen %llu)", (unsigned long long)s.generation);
            break;
        }
    }
    return 0;
}

static void ctl_concurrent_commits(void)
{
    enum { COMMITTERS = 4, GETTERS = 2 };
    ctl_fx f;
    dmsfz_ctl *c;
    ctl_thread th[COMMITTERS + GETTERS];
    HANDLE h[COMMITTERS + GETTERS];
    volatile LONG stop = 0;
    int i;
    int per = tf_long_mode ? 1500 : 400;
    dmsfz_ctl_info info;
    dmsfz_ctl_state st;

    fx_init(&f);
    c = fx_open(&f, NULL);
    memset(th, 0, sizeof(th));
    memset(h, 0, sizeof(h));
    for (i = 0; i < COMMITTERS + GETTERS; i++) {
        th[i].c = c;
        th[i].id = i + 1;
        th[i].commits = per;
        th[i].stop = &stop;
        h[i] = tp_thread_start(i < COMMITTERS ? ctl_committer : ctl_getter, &th[i]);
        TF_CHECK(h[i] != NULL);
    }
    TF_CHECK(WaitForMultipleObjects(COMMITTERS, h, TRUE, 120000) != WAIT_TIMEOUT);
    InterlockedExchange(&stop, 1);
    TF_CHECK(WaitForMultipleObjects(GETTERS, h + COMMITTERS, TRUE, 120000) != WAIT_TIMEOUT);
    tp_thread_join_all(h, COMMITTERS + GETTERS);
    TF_CHECK_MSG(tf_thread_failures() == 0, "worker failures");

    dmsfz_ctl_close(c);
    c = fx_open(&f, &info);
    dmsfz_ctl_get(c, &st, &info);
    TF_EQ_U64(info.sequence, (uint64_t)COMMITTERS * (uint64_t)per); /* every commit got its own sequence number */
    TF_CHECK(coherent(&st));
    TF_EQ_U64(st.generation % 1000000u, (uint64_t)per - 1u); /* the last commit of some thread */
    dmsfz_ctl_close(c);
    fx_done(&f, "ctl_concurrent");
}

void register_ctl_tests(void)
{
    TF_REGISTER(ctl_record_vector_and_validation);
    TF_REGISTER(ctl_basic_commit_and_ab_alternation);
    TF_REGISTER(ctl_torn_write_every_offset);
    TF_REGISTER(ctl_corruption_every_offset);
    TF_REGISTER(ctl_both_invalid_fails_safe);
    TF_REGISTER(ctl_commit_failure_semantics);
    TF_REGISTER(ctl_equal_sequence_tie_prefers_frozen);
    TF_REGISTER(ctl_open_io_errors);
    TF_REGISTER(ctl_allocation_failures);
    TF_REGISTER(ctl_boot_transition_table);
    TF_REGISTER(ctl_boot_sequence_on_medium);
    TF_REGISTER(ctl_concurrent_commits);
}
