/*
 * Test rig: assembles platform shim + base device + overlay medium + engine so
 * individual tests stay short.  Test-only code.
 */
#ifndef TEST_RIG_H
#define TEST_RIG_H

#include "test_platform.h"

enum { RIG_OVL_RAM = 0, RIG_OVL_MEMFILE = 1, RIG_OVL_WINFILE = 2 };

typedef struct rig_params {
    uint64_t volume_size;
    uint32_t sector_size;
    uint32_t block_size;
    int overlay_kind;         /* RIG_OVL_* */
    uint64_t overlay_max;     /* backend capacity and engine limit; 0 = whole volume */
    uint64_t warn;            /* 0 = engine default */
    uint64_t crit;
    uint32_t flags;           /* DMSFZ_ENGINE_FLAG_* */
    uint32_t stripes;         /* 0 = engine default */
    int base_kind;            /* TP_BASE_* */
    uint64_t base_seed;
    uint64_t generation;      /* disk overlay session generation */
    uint32_t ram_chunk_bytes; /* 0 = backend default */
    int use_clock;            /* provide now_ns to the engine */
    int events;               /* capture level events */
    int lock_check;           /* verify lock order (default on) */
    uint8_t volume_id[16];
    uint8_t boot_id[16];
} rig_params;

#define RIG_MAX_EVENTS 512

typedef struct rig_event {
    uint32_t old_level;
    uint32_t new_level;
    uint64_t used_bytes;
} rig_event;

typedef struct rig {
    rig_params p;
    tp_env env;
    tp_base base;
    tp_memfile memfile;
    tp_winfile winfile;
    int have_base;
    int have_medium;
    dmsfz_engine *engine;
    dmsfz_disk_overlay_info disk_info;
    uint8_t base_hash[32];
    int has_hash;
    rig_event events[RIG_MAX_EVENTS];
    volatile LONG nevents;
    volatile LONG latency_calls[3];
} rig;

void rig_params_default(rig_params *p);

/* Creates the base device and the overlay medium (not the engine).
 * Returns 0 on failure (resources), 1 on success. */
int rig_setup(rig *r, const rig_params *p);

/* Creates backend + engine.  May fail (e.g. under allocation fault injection),
 * in which case no engine exists and nothing leaks. */
dmsfz_status rig_open_engine(rig *r);

/* Destroys the engine (and its backend) but keeps the media, so a later
 * rig_open_engine() models the next boot session over the same overlay file. */
void rig_close_engine(rig *r);

/* Destroys everything.  Returns non-zero when the shim saw a leak, a bad free
 * or a lock-order violation. */
int rig_teardown(rig *r);

/* Fails the current test if the base image differs from its original hash.
 * (Also true by construction: MEM bases are PAGE_READONLY, FILE bases are read
 * only handles.) */
void rig_check_base_untouched(rig *r);

/* Reads [offset, offset+len) through the engine in odd-sized pieces and
 * compares with `expected`.  Returns 1 if identical, else prints the first
 * mismatch and returns 0. */
int rig_compare(rig *r, const uint8_t *expected, uint64_t offset, size_t len);

/* Expected baseline content of a byte range. */
void rig_base_bytes(const rig *r, uint64_t offset, void *buf, size_t len);

/* Number of redirected blocks according to is_redirected() over the volume. */
uint64_t rig_count_redirected(rig *r);

#endif /* TEST_RIG_H */
