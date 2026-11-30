/*
 * Building-block tests: CRC32C, SHA-256 (the harness's own hash), status names,
 * on-disk header vectors, radix block map, slot allocator, config validation.
 */
#include <stdlib.h>
#include <string.h>

#include "dmsfz_blockmap.h"
#include "dmsfz_crc32c.h"
#include "dmsfz_slots.h"
#include "test_rig.h"

static void hex_encode(const uint8_t *p, size_t n, char *out)
{
    static const char digits[] = "0123456789abcdef";
    size_t i;
    for (i = 0; i < n; i++) {
        out[i * 2] = digits[p[i] >> 4];
        out[i * 2 + 1] = digits[p[i] & 15u];
    }
    out[n * 2] = '\0';
}

static void hex_decode(const char *hex, uint8_t *out, size_t n)
{
    size_t i;
    for (i = 0; i < n; i++) {
        unsigned v;
        char tmp[3];
        tmp[0] = hex[i * 2];
        tmp[1] = hex[i * 2 + 1];
        tmp[2] = '\0';
        v = (unsigned)strtoul(tmp, NULL, 16);
        out[i] = (uint8_t)v;
    }
}

/* ------------------------------------------------------------------------ */

static void crc32c_vectors(void)
{
    uint8_t buf[32];
    uint8_t big[100];
    size_t i;

    /* The standard check value and the RFC 3720 (iSCSI) appendix B.4 vectors. */
    TF_EQ_U64(dmsfz_crc32c("123456789", 9), 0xE3069283u);
    TF_EQ_U64(dmsfz_crc32c("", 0), 0u);
    memset(buf, 0x00, 32);
    TF_EQ_U64(dmsfz_crc32c(buf, 32), 0x8A9136AAu);
    memset(buf, 0xFF, 32);
    TF_EQ_U64(dmsfz_crc32c(buf, 32), 0x62A8AB43u);
    for (i = 0; i < 32; i++) {
        buf[i] = (uint8_t)i;
    }
    TF_EQ_U64(dmsfz_crc32c(buf, 32), 0x46DD794Eu);
    for (i = 0; i < 32; i++) {
        buf[i] = (uint8_t)(31 - i);
    }
    TF_EQ_U64(dmsfz_crc32c(buf, 32), 0x113FDB5Cu);

    /* Incremental computation is equivalent at every split point. */
    for (i = 0; i < sizeof(big); i++) {
        big[i] = (uint8_t)(i * 7 + 3);
    }
    {
        uint32_t whole = dmsfz_crc32c(big, sizeof(big));
        for (i = 0; i <= sizeof(big); i++) {
            uint32_t part = dmsfz_crc32c_extend(dmsfz_crc32c(big, i), big + i, sizeof(big) - i);
            TF_EQ_U64(part, whole);
        }
    }
}

static void sha256_selfcheck(void)
{
    uint8_t d[32];
    char hex[65];
    uint8_t *mega;
    tp_sha256 c;
    size_t i;

    tp_sha256_buf("abc", 3, d);
    hex_encode(d, 32, hex);
    TF_CHECK_MSG(strcmp(hex, "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad") == 0,
                 "sha256(abc) = %s", hex);
    tp_sha256_buf("", 0, d);
    hex_encode(d, 32, hex);
    TF_CHECK_MSG(strcmp(hex, "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855") == 0,
                 "sha256() = %s", hex);

    /* One million 'a', fed in odd pieces. */
    mega = (uint8_t *)malloc(1000000);
    TF_CHECK(mega != NULL);
    memset(mega, 'a', 1000000);
    tp_sha256_init(&c);
    for (i = 0; i < 1000000;) {
        size_t n = 1 + (i * 31) % 997;
        if (n > 1000000 - i) {
            n = 1000000 - i;
        }
        tp_sha256_update(&c, mega + i, n);
        i += n;
    }
    tp_sha256_final(&c, d);
    free(mega);
    hex_encode(d, 32, hex);
    TF_CHECK_MSG(strcmp(hex, "cdc76e5c9914fb9281a1c7e284d73e67f1809a48a497200e046d39ccc7112cd0") == 0,
                 "sha256(1M a) = %s", hex);
}

static void status_strings(void)
{
    dmsfz_status s;

    for (s = 0; s <= DMSFZ_STATUS_OVERFLOW; s++) {
        const char *n = dmsfz_status_string(s);
        TF_CHECK(n != NULL);
        TF_CHECK(strncmp(n, "DMSFZ_STATUS_", 13) == 0);
        TF_CHECK(strcmp(n, "DMSFZ_STATUS_UNKNOWN") != 0);
    }
    TF_CHECK(strcmp(dmsfz_status_string(12345), "DMSFZ_STATUS_UNKNOWN") == 0);
    TF_CHECK(strcmp(dmsfz_status_string(-1), "DMSFZ_STATUS_UNKNOWN") == 0);
}

/* ---- on-disk format test vectors (computed independently in Python; the same
 *      bytes are printed in STORAGE_ENGINE_DESIGN.md) ------------------------ */

static const char k_overlay_header_hex[] =
    "444d53465a4f564c010000008000000000112233445566778899aabbccddeeff"
    "000000400000000000020000001000000700000000000000a0a1a2a3a4a5a6a7"
    "a8a9aaabacadaeaf000000100000000000100000000000000000000000000000"
    "00000000000000000000000000000000000000000000000000000000629afb5e";

static void overlay_header_vector_and_roundtrip(void)
{
    uint8_t expected[128];
    uint8_t got[128];
    dmsfz_overlay_header h;
    dmsfz_overlay_header d;
    size_t i;

    hex_decode(k_overlay_header_hex, expected, 128);
    TF_EQ_U64(dmsfz_crc32c(expected, 124), 0x5EFB9A62u);

    memset(&h, 0, sizeof(h));
    h.version = 1;
    h.header_size = 128;
    for (i = 0; i < 16; i++) {
        h.volume_id[i] = (uint8_t)(i * 0x11);
        h.boot_id[i] = (uint8_t)(0xA0 + i);
    }
    h.volume_size_bytes = 1ull << 30;
    h.sector_size = 512;
    h.block_size = 4096;
    h.session_generation = 7;
    h.capacity_bytes = 256ull << 20;
    h.data_offset = 4096;
    h.flags = 0;

    memset(got, 0xEE, sizeof(got));
    dmsfz_overlay_header_encode(&h, got);
    TF_CHECK_MSG(memcmp(got, expected, 128) == 0, "encoded header differs from the documented vector");

    memset(&d, 0, sizeof(d));
    TF_OK(dmsfz_overlay_header_decode(expected, &d));
    TF_EQ_U64(d.version, 1);
    TF_EQ_U64(d.header_size, 128);
    TF_CHECK(memcmp(d.volume_id, h.volume_id, 16) == 0);
    TF_CHECK(memcmp(d.boot_id, h.boot_id, 16) == 0);
    TF_EQ_U64(d.volume_size_bytes, 1ull << 30);
    TF_EQ_U64(d.sector_size, 512);
    TF_EQ_U64(d.block_size, 4096);
    TF_EQ_U64(d.session_generation, 7);
    TF_EQ_U64(d.capacity_bytes, 256ull << 20);
    TF_EQ_U64(d.data_offset, 4096);
}

static void overlay_header_bitflip_detection(void)
{
    uint8_t good[128];
    uint8_t bad[128];
    dmsfz_overlay_header d;
    size_t byte;
    int bit;

    hex_decode(k_overlay_header_hex, good, 128);
    for (byte = 0; byte < 128; byte++) {
        for (bit = 0; bit < 8; bit++) {
            memcpy(bad, good, 128);
            bad[byte] ^= (uint8_t)(1u << bit);
            TF_STATUS(DMSFZ_STATUS_CORRUPT, dmsfz_overlay_header_decode(bad, &d));
        }
    }

    /* A correctly checksummed header of an unknown version is UNSUPPORTED, not CORRUPT. */
    memcpy(bad, good, 128);
    bad[8] = 2;
    {
        uint32_t crc = dmsfz_crc32c(bad, 124);
        bad[124] = (uint8_t)crc;
        bad[125] = (uint8_t)(crc >> 8);
        bad[126] = (uint8_t)(crc >> 16);
        bad[127] = (uint8_t)(crc >> 24);
    }
    TF_STATUS(DMSFZ_STATUS_UNSUPPORTED, dmsfz_overlay_header_decode(bad, &d));
}

/* ---- validating the validator: the shim's lock-order checker ----------------- */

static void shim_lock_order_checker(void)
{
    tp_env env;
    const dmsfz_platform *pl;
    void *a;
    void *b;

    tp_env_init(&env, 1, 0);
    pl = &env.plat;
    a = pl->lock_create(pl->context, DMSFZ_LOCK_RW);
    b = pl->lock_create(pl->context, DMSFZ_LOCK_RW);
    TF_CHECK(a != NULL && b != NULL);

    /* Ascending acquisition and LIFO release are what the engine does: no violation. */
    pl->lock_acquire_exclusive(pl->context, a);
    pl->lock_acquire_shared(pl->context, b);
    pl->lock_release_shared(pl->context, b);
    pl->lock_release_exclusive(pl->context, a);
    TF_EQ_U64(env.order_violations, 0);

    /* Descending acquisition must be reported (this is what a locking bug looks like). */
    pl->lock_acquire_exclusive(pl->context, b);
    pl->lock_acquire_exclusive(pl->context, a);
    TF_EQ_U64(env.order_violations, 1);
    /* Releasing out of LIFO order must be reported too. */
    pl->lock_release_exclusive(pl->context, b);
    TF_EQ_U64(env.order_violations, 2);
    pl->lock_release_exclusive(pl->context, a);
    TF_CHECK(env.order_violations >= 3);

    pl->lock_destroy(pl->context, a);
    pl->lock_destroy(pl->context, b);
    TF_EQ_U64(env.live_allocs, 0);
    TF_EQ_U64(env.bad_frees, 0);

    /* The allocation tracker also catches a free() with the wrong size. */
    {
        void *m = pl->alloc(pl->context, 100, DMSFZ_TAG_ENGINE);
        TF_CHECK(m != NULL);
        pl->free(pl->context, m, 99, DMSFZ_TAG_ENGINE);
        TF_EQ_U64(env.bad_frees, 1);
        pl->free(pl->context, m, 100, DMSFZ_TAG_ENGINE); /* the real free still works */
        TF_EQ_U64(env.live_allocs, 0);
    }
}

/* ---- block map ------------------------------------------------------------ */

static void bm_basic(void)
{
    static const uint64_t sizes[] = { 1, 2, 63, 64, 65, 4096, 32768, 32769, 1ull << 20,
                                      1ull << 29, 1ull << 40, 1ull << 53 };
    size_t si;

    for (si = 0; si < sizeof(sizes) / sizeof(sizes[0]); si++) {
        tp_env env;
        dmsfz_blockmap m;
        uint64_t n = sizes[si];
        uint64_t probes[8];
        size_t np = 0;
        size_t i;
        uint64_t leaves = 0;

        tp_env_init(&env, 1, 0);
        TF_OK(dmsfz_bm_init(&m, &env.plat, n));
        TF_CHECK(m.levels >= 1 && m.levels <= DMSFZ_BM_MAX_LEVELS);
        TF_CHECK(m.root_entries >= 1 && m.root_entries <= DMSFZ_BM_NODE_FANOUT);
        /* Nothing proportional to the volume is allocated up front. */
        TF_CHECK_MSG(dmsfz_bm_memory_bytes(&m) <= 4096u, "root array too large: %llu",
                     (unsigned long long)dmsfz_bm_memory_bytes(&m));

        probes[np++] = 0;
        probes[np++] = n - 1;
        probes[np++] = n / 2;
        if (n > 63) probes[np++] = 63;
        if (n > 64) probes[np++] = 64;
        if (n > 4097) probes[np++] = 4097;

        for (i = 0; i < np; i++) {
            uint32_t *leaf = (uint32_t *)1;
            uint32_t *leaf2;
            uint64_t skip = 0;
            uint64_t b = probes[i];
            uint32_t idx = (uint32_t)(b & (DMSFZ_BM_LEAF_ENTRIES - 1u));
            uint32_t j;
            int fresh_leaf;

            TF_OK(dmsfz_bm_get_leaf(&m, b, 0, &leaf, &skip));
            if (leaf == NULL) {
                TF_CHECK_MSG(skip > b, "skip hint must move forward (block %llu skip %llu)",
                             (unsigned long long)b, (unsigned long long)skip);
                fresh_leaf = 1;
            } else {
                fresh_leaf = 0; /* an earlier probe in the same leaf created it */
            }
            TF_OK(dmsfz_bm_get_leaf(&m, b, 1, &leaf2, NULL));
            TF_CHECK(leaf2 != NULL);
            if (!fresh_leaf) {
                TF_CHECK(leaf2 == leaf);
            } else {
                leaves++;
            }
            for (j = 0; j < DMSFZ_BM_LEAF_ENTRIES; j++) {
                if (fresh_leaf) {
                    TF_EQ_U64(leaf2[j], DMSFZ_SLOT_NONE);
                }
            }
            leaf2[idx] = (uint32_t)(i + 1000u);
            {
                uint32_t *again = NULL;
                TF_OK(dmsfz_bm_get_leaf(&m, b, 0, &again, NULL));
                TF_CHECK(again == leaf2);
                TF_EQ_U64(again[idx], i + 1000u);
            }
        }
        TF_EQ_U64(dmsfz_bm_leaf_count(&m), leaves);

        {
            uint32_t *leaf = NULL;
            TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_bm_get_leaf(&m, n, 1, &leaf, NULL));
            TF_CHECK(leaf == NULL);
        }
        dmsfz_bm_destroy(&m);
        TF_CHECK(tp_env_check_clean(&env, "bm_basic") == 0);
    }
}

static void bm_2tib_sparse(void)
{
    tp_env env;
    dmsfz_blockmap m;
    const uint64_t nblocks = 1ull << 29; /* 2 TiB of 4 KiB blocks */
    tf_rng rng;
    uint64_t *blocks;
    const size_t count = 2000;
    size_t i;
    uint64_t b;
    uint64_t steps = 0;
    uint64_t found = 0;

    tp_env_init(&env, 1, 0);
    tf_rng_seed(&rng, tf_derive_seed(0xB2));
    TF_OK(dmsfz_bm_init(&m, &env.plat, nblocks));
    TF_CHECK_MSG(m.levels == 3, "2 TiB / 4 KiB should need 3 pointer levels, got %u", m.levels);
    TF_EQ_U64(m.root_entries, 32);
    TF_CHECK(dmsfz_bm_memory_bytes(&m) == 32u * sizeof(void *));

    blocks = (uint64_t *)malloc(count * sizeof(uint64_t));
    TF_CHECK(blocks != NULL);
    for (i = 0; i < count; i++) {
        uint32_t *leaf = NULL;
        blocks[i] = tf_rng_below(&rng, nblocks);
        TF_OK(dmsfz_bm_get_leaf(&m, blocks[i], 1, &leaf, NULL));
        leaf[blocks[i] & 63u] = (uint32_t)i;
    }
    /* 2000 scattered entries: bounded by one leaf + one level-1 node each. */
    TF_CHECK_MSG(dmsfz_bm_memory_bytes(&m) < count * (256u + 4096u) + 64u * 1024u,
                 "map memory %llu too large", (unsigned long long)dmsfz_bm_memory_bytes(&m));

    /* Walk the whole 2 TiB index space using the skip hints. */
    b = 0;
    while (b < nblocks) {
        uint32_t *leaf = NULL;
        uint64_t skip = 0;
        TF_OK(dmsfz_bm_get_leaf(&m, b, 0, &leaf, &skip));
        steps++;
        if (leaf == NULL) {
            TF_CHECK(skip > b);
            b = skip;
        } else {
            uint32_t j;
            for (j = 0; j < DMSFZ_BM_LEAF_ENTRIES; j++) {
                if (leaf[j] != DMSFZ_SLOT_NONE) {
                    found++;
                }
            }
            b = (b | 63u) + 1u;
        }
    }
    {
        /* Duplicates in the random set overwrite each other; compare against a recount. */
        uint64_t distinct = 0;
        size_t k;
        for (i = 0; i < count; i++) {
            int dup = 0;
            for (k = 0; k < i; k++) {
                if (blocks[k] == blocks[i]) {
                    dup = 1;
                    break;
                }
            }
            distinct += dup ? 0u : 1u;
        }
        TF_EQ_U64(found, distinct);
    }
    TF_CHECK_MSG(steps < 5000000u, "skip walk took %llu steps", (unsigned long long)steps);
    free(blocks);
    dmsfz_bm_destroy(&m);
    TF_CHECK(tp_env_check_clean(&env, "bm_2tib_sparse") == 0);
}

static void bm_alloc_failure(void)
{
    LONG64 k;

    for (k = 1; k <= 8; k++) {
        tp_env env;
        dmsfz_blockmap m;
        uint32_t *leaf = NULL;
        dmsfz_status st;
        const uint64_t far_block = (1ull << 29) - 5u;

        tp_env_init(&env, 1, 0);
        env.fail_at = k;
        st = dmsfz_bm_init(&m, &env.plat, 1ull << 29);
        if (st != DMSFZ_STATUS_OK) {
            TF_EQ_U64(k, 1);
            TF_STATUS(DMSFZ_STATUS_INSUFFICIENT_RESOURCES, st);
            tp_env_clear_faults(&env);
            TF_CHECK(tp_env_check_clean(&env, "bm_alloc_failure/init") == 0);
            continue;
        }
        /* A far block needs a level-2 node, a level-1 node and a leaf (3 allocations,
         * attempts 2..4).  Whichever one fails, a retry must succeed and nothing may be
         * left half-linked. */
        st = dmsfz_bm_get_leaf(&m, far_block, 1, &leaf, NULL);
        if (k >= 2 && k <= 4) {
            TF_STATUS(DMSFZ_STATUS_INSUFFICIENT_RESOURCES, st);
            TF_CHECK(leaf == NULL);
            {
                uint32_t *probe = (uint32_t *)1;
                TF_OK(dmsfz_bm_get_leaf(&m, far_block, 0, &probe, NULL));
                TF_CHECK(probe == NULL); /* still unmapped, not corrupt */
            }
            tp_env_clear_faults(&env);
            TF_OK(dmsfz_bm_get_leaf(&m, far_block, 1, &leaf, NULL));
        } else {
            TF_OK(st);
        }
        TF_CHECK(leaf != NULL);
        leaf[far_block & 63u] = 77;
        {
            uint32_t *again = NULL;
            TF_OK(dmsfz_bm_get_leaf(&m, far_block, 0, &again, NULL));
            TF_CHECK(again != NULL && again[far_block & 63u] == 77u);
        }
        dmsfz_bm_destroy(&m);
        TF_CHECK(tp_env_check_clean(&env, "bm_alloc_failure") == 0);
    }
}

/* ---- slot allocator --------------------------------------------------------- */

static void slots_basic(void)
{
    tp_env env;
    dmsfz_slotmap sm;
    uint32_t s = 0;
    uint32_t i;
    uint8_t *seen;
    tf_rng rng;

    tp_env_init(&env, 1, 0);
    tf_rng_seed(&rng, tf_derive_seed(0x51));
    TF_OK(dmsfz_slots_init(&sm, &env.plat, 100000));
    TF_EQ_U64(sm.pages_len, 4); /* ceil(100000 / 32768) */
    TF_EQ_U64(dmsfz_slots_available(&sm), 100000);

    for (i = 0; i < 70000; i++) {
        TF_OK(dmsfz_slots_alloc(&sm, &s));
        TF_EQ_U64(s, i); /* dense, lowest first */
    }
    TF_EQ_U64(sm.used, 70000);

    /* Freed slots are reused lowest first. */
    TF_CHECK(dmsfz_slots_free(&sm, 1000) == 1);
    TF_CHECK(dmsfz_slots_free(&sm, 5) == 1);
    TF_CHECK(dmsfz_slots_free(&sm, 69999) == 1);
    TF_CHECK(dmsfz_slots_free(&sm, 5) == 0);        /* double free is ignored */
    TF_CHECK(dmsfz_slots_free(&sm, 100001) == 0);   /* out of range */
    TF_CHECK(dmsfz_slots_free(&sm, 90000) == 0);    /* never allocated */
    TF_EQ_U64(sm.used, 69997);
    TF_OK(dmsfz_slots_alloc(&sm, &s)); TF_EQ_U64(s, 5);
    TF_OK(dmsfz_slots_alloc(&sm, &s)); TF_EQ_U64(s, 1000);
    TF_OK(dmsfz_slots_alloc(&sm, &s)); TF_EQ_U64(s, 69999);
    TF_OK(dmsfz_slots_alloc(&sm, &s)); TF_EQ_U64(s, 70000);

    /* Random churn: every handed-out slot is unique and below the limit. */
    seen = (uint8_t *)calloc(100000, 1);
    TF_CHECK(seen != NULL);
    {
        uint32_t held[2000];
        uint32_t nheld = 0;
        uint32_t round;
        /* mark current holdings: slots 0..70000 minus none (all allocated) */
        for (i = 0; i <= 70000; i++) {
            seen[i] = 1;
        }
        for (round = 0; round < 20000; round++) {
            if (nheld < 2000 && (tf_rng_below(&rng, 2) == 0 || nheld == 0)) {
                if (dmsfz_slots_alloc(&sm, &s) == DMSFZ_STATUS_OK) {
                    TF_CHECK(s < 100000);
                    TF_CHECK_MSG(!seen[s], "slot %u handed out twice", s);
                    seen[s] = 1;
                    held[nheld++] = s;
                }
            } else {
                uint32_t pick = (uint32_t)tf_rng_below(&rng, nheld);
                TF_CHECK(dmsfz_slots_free(&sm, held[pick]) == 1);
                seen[held[pick]] = 0;
                held[pick] = held[--nheld];
            }
        }
        {
            uint32_t popcount = 0;
            for (i = 0; i < 100000; i++) {
                popcount += seen[i];
            }
            TF_EQ_U64(sm.used, popcount);
        }
    }
    free(seen);

    /* Lowering the horizon: nothing at or above it is handed out any more. */
    dmsfz_slots_lower_limit(&sm, 60000);
    TF_EQ_U64(sm.limit, 60000);
    dmsfz_slots_lower_limit(&sm, 90000); /* never raises */
    TF_EQ_U64(sm.limit, 60000);
    TF_STATUS(DMSFZ_STATUS_OVERLAY_FULL, dmsfz_slots_alloc(&sm, &s)); /* used > limit */
    TF_EQ_U64(dmsfz_slots_available(&sm), 0);

    dmsfz_slots_destroy(&sm);
    TF_CHECK(tp_env_check_clean(&env, "slots_basic") == 0);
}

static void slots_alloc_failure(void)
{
    tp_env env;
    dmsfz_slotmap sm;
    uint32_t s = 0;
    uint32_t i;
    LONG64 before;

    tp_env_init(&env, 1, 0);
    TF_OK(dmsfz_slots_init(&sm, &env.plat, 100000));
    for (i = 0; i < DMSFZ_SLOTS_PAGE_SLOTS; i++) {
        TF_OK(dmsfz_slots_alloc(&sm, &s)); /* fills exactly page 0 */
    }
    before = tp_env_attempts(&env);
    env.fail_at = before + 1; /* the page allocation for slots 32768.. */
    TF_STATUS(DMSFZ_STATUS_INSUFFICIENT_RESOURCES, dmsfz_slots_alloc(&sm, &s));
    TF_EQ_U64(sm.used, DMSFZ_SLOTS_PAGE_SLOTS);
    tp_env_clear_faults(&env);
    TF_OK(dmsfz_slots_alloc(&sm, &s));
    TF_EQ_U64(s, DMSFZ_SLOTS_PAGE_SLOTS);

    dmsfz_slots_destroy(&sm);
    TF_CHECK(tp_env_check_clean(&env, "slots_alloc_failure") == 0);
}

/* ---- engine configuration ---------------------------------------------------- */

typedef struct cfg_rig {
    tp_env env;
    tp_base base;
    dmsfz_engine_config cfg;
    dmsfz_overlay_backend backend;
} cfg_rig;

static void cfg_rig_init(cfg_rig *c)
{
    dmsfz_ram_overlay_config rc;

    memset(c, 0, sizeof(*c));
    tp_env_init(&c->env, 1, 0);
    TF_CHECK(tp_base_init(&c->base, TP_BASE_SYNTH, 1u << 20, 1, NULL));
    rc.capacity_bytes = 1u << 20;
    rc.chunk_bytes = 0;
    TF_OK(dmsfz_overlay_ram_create(&c->env.plat, &rc, &c->backend));
    dmsfz_engine_config_init(&c->cfg);
    c->cfg.platform = c->env.plat;
    c->cfg.base = tp_base_ops(&c->base);
    c->cfg.backend = c->backend;
    c->cfg.volume_size_bytes = 1u << 20;
    c->cfg.sector_size = 512;
    c->cfg.block_size = 4096;
}

static void cfg_expect(cfg_rig *c, dmsfz_status expected, const char *what)
{
    dmsfz_engine *e = NULL;
    dmsfz_status st = dmsfz_engine_create(&c->cfg, &e);

    if (st != expected) {
        tf_fail(__FILE__, __LINE__, "config case '%s': got %s, expected %s", what,
                dmsfz_status_string(st), dmsfz_status_string(expected));
    }
    if (st == DMSFZ_STATUS_OK) {
        TF_CHECK(e != NULL);
        dmsfz_engine_destroy(e); /* also destroys the backend */
        c->backend.context = NULL;
    } else {
        TF_CHECK(e == NULL);
    }
}

static void engine_config_validation(void)
{
    cfg_rig c;
    dmsfz_engine_config good;
    uint32_t i;

    cfg_rig_init(&c);
    good = c.cfg;

#define BAD(what, stmt) \
    do { \
        c.cfg = good; \
        stmt; \
        cfg_expect(&c, DMSFZ_STATUS_INVALID_PARAMETER, what); \
    } while (0)

    BAD("struct_size", c.cfg.struct_size = 1);
    BAD("sector 0", c.cfg.sector_size = 0);
    BAD("sector 100", c.cfg.sector_size = 100);
    BAD("sector 1024", c.cfg.sector_size = 1024);
    BAD("block 3000", c.cfg.block_size = 3000);
    BAD("block 256", c.cfg.block_size = 256);
    BAD("block 2 MiB", c.cfg.block_size = 2u << 20);
    BAD("block < sector", (c.cfg.sector_size = 4096, c.cfg.block_size = 512));
    BAD("volume 0", c.cfg.volume_size_bytes = 0);
    BAD("volume not sector multiple", c.cfg.volume_size_bytes = (1u << 20) + 100);
    BAD("volume too large", c.cfg.volume_size_bytes = DMSFZ_MAX_VOLUME_BYTES + 512);
    BAD("stripes 3", c.cfg.lock_stripes = 3);
    BAD("stripes 128", c.cfg.lock_stripes = 128);
    BAD("overlay_max < block", c.cfg.overlay_max_bytes = 100);
    BAD("overlay_max > backend", c.cfg.overlay_max_bytes = (1u << 20) + 4096);
    BAD("warning > critical", (c.cfg.warning_threshold_bytes = 900000, c.cfg.critical_threshold_bytes = 800000));
    BAD("critical > max", (c.cfg.warning_threshold_bytes = 1000, c.cfg.critical_threshold_bytes = (1u << 20) + 1));
    BAD("unknown flag", c.cfg.flags = 0x80);
    BAD("no base read", c.cfg.base.read = NULL);
    BAD("no backend read", c.cfg.backend.read = NULL);
    BAD("no backend write", c.cfg.backend.write = NULL);
    BAD("no backend flush", c.cfg.backend.flush = NULL);
    BAD("no backend destroy", c.cfg.backend.destroy = NULL);
    BAD("no alloc", c.cfg.platform.alloc = NULL);
    BAD("no free", c.cfg.platform.free = NULL);
    BAD("no lock_create", c.cfg.platform.lock_create = NULL);
    BAD("no lock_acquire_shared", c.cfg.platform.lock_acquire_shared = NULL);
    BAD("no lock_release_exclusive", c.cfg.platform.lock_release_exclusive = NULL);
#undef BAD

    /* NULL arguments. */
    {
        dmsfz_engine *e = NULL;
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_create(NULL, &e));
        TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_engine_create(&good, NULL));
    }

    /* Valid variants: defaults (0 means default) and every legal stripe count. */
    c.cfg = good;
    c.cfg.block_size = 0;
    c.cfg.lock_stripes = 0;
    c.cfg.overlay_max_bytes = 0;
    cfg_expect(&c, DMSFZ_STATUS_OK, "defaults");
    for (i = 1; i <= 64; i <<= 1) {
        dmsfz_ram_overlay_config rc;
        rc.capacity_bytes = 1u << 20;
        rc.chunk_bytes = 0;
        TF_OK(dmsfz_overlay_ram_create(&c.env.plat, &rc, &c.backend));
        c.cfg = good;
        c.cfg.backend = c.backend;
        c.cfg.lock_stripes = i;
        cfg_expect(&c, DMSFZ_STATUS_OK, "stripes");
    }
    {
        dmsfz_ram_overlay_config rc;
        rc.capacity_bytes = 1u << 20;
        rc.chunk_bytes = 0;
        TF_OK(dmsfz_overlay_ram_create(&c.env.plat, &rc, &c.backend));
        c.cfg = good;
        c.cfg.backend = c.backend;
        c.cfg.sector_size = 4096;
        c.cfg.block_size = 4096;
        cfg_expect(&c, DMSFZ_STATUS_OK, "4096/4096");
    }

    tp_base_destroy(&c.base);
    TF_CHECK(tp_env_check_clean(&c.env, "engine_config_validation") == 0);
}

/* ---- RAM overlay preallocation (system volume write path) -------------------- */

static void ram_preallocate(void)
{
    tp_env env;
    dmsfz_ram_overlay_config rc;
    dmsfz_overlay_backend be;
    dmsfz_overlay_backend fake;
    uint8_t pattern[512];
    uint8_t back[512];
    LONG64 before;
    LONG64 k;
    uint64_t off;

    memset(&rc, 0, sizeof(rc));
    memset(pattern, 0xA5, sizeof(pattern));

    /* Success: every chunk exists, later writes never allocate, data round-trips, destroy frees all. */
    tp_env_init(&env, 1, 0);
    rc.capacity_bytes = 256u * 4096u;
    rc.chunk_bytes = 4096;
    TF_OK(dmsfz_overlay_ram_create(&env.plat, &rc, &be));
    TF_EQ_U64(be.memory_bytes(be.context), 256u * sizeof(void *));
    TF_OK(dmsfz_overlay_ram_preallocate(&be));
    TF_EQ_U64(be.memory_bytes(be.context), 256u * sizeof(void *) + 256u * 4096u);
    before = tp_env_attempts(&env);
    for (off = 0; off < rc.capacity_bytes; off += 4096u * 7u) {
        TF_OK(be.write(be.context, off, pattern, sizeof(pattern)));
        memset(back, 0, sizeof(back));
        TF_OK(be.read(be.context, off, back, sizeof(back)));
        TF_CHECK(memcmp(back, pattern, sizeof(back)) == 0);
    }
    TF_EQ_U64((uint64_t)tp_env_attempts(&env), (uint64_t)before);
    /* Idempotent. */
    TF_OK(dmsfz_overlay_ram_preallocate(&be));
    TF_EQ_U64(be.memory_bytes(be.context), 256u * sizeof(void *) + 256u * 4096u);
    be.destroy(be.context);
    TF_CHECK(tp_env_check_clean(&env, "ram_preallocate/ok") == 0);

    /* Allocation failure part way: reported, nothing leaks after destroy. */
    for (k = 1; k <= 4; k++) {
        tp_env_init(&env, 1, 0);
        TF_OK(dmsfz_overlay_ram_create(&env.plat, &rc, &be));
        env.fail_at = tp_env_attempts(&env) + 1 + (k * 50);
        TF_STATUS(DMSFZ_STATUS_INSUFFICIENT_RESOURCES, dmsfz_overlay_ram_preallocate(&be));
        tp_env_clear_faults(&env);
        TF_CHECK(be.memory_bytes(be.context) > 256u * sizeof(void *));
        TF_CHECK(be.memory_bytes(be.context) < 256u * sizeof(void *) + 256u * 4096u);
        /* A retry completes the job. */
        TF_OK(dmsfz_overlay_ram_preallocate(&be));
        TF_EQ_U64(be.memory_bytes(be.context), 256u * sizeof(void *) + 256u * 4096u);
        be.destroy(be.context);
        TF_CHECK(tp_env_check_clean(&env, "ram_preallocate/fail") == 0);
    }

    /* Not a RAM backend, or no backend at all. */
    memset(&fake, 0, sizeof(fake));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_ram_preallocate(NULL));
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_ram_preallocate(&fake));
    fake.context = &env;
    fake.read = NULL;
    TF_STATUS(DMSFZ_STATUS_INVALID_PARAMETER, dmsfz_overlay_ram_preallocate(&fake));
}

void register_basic_tests(void)
{
    TF_REGISTER(ram_preallocate);
    TF_REGISTER(crc32c_vectors);
    TF_REGISTER(sha256_selfcheck);
    TF_REGISTER(status_strings);
    TF_REGISTER(overlay_header_vector_and_roundtrip);
    TF_REGISTER(overlay_header_bitflip_detection);
    TF_REGISTER(shim_lock_order_checker);
    TF_REGISTER(bm_basic);
    TF_REGISTER(bm_2tib_sparse);
    TF_REGISTER(bm_alloc_failure);
    TF_REGISTER(slots_basic);
    TF_REGISTER(slots_alloc_failure);
    TF_REGISTER(engine_config_validation);
}
