/*
 * User-mode implementation of the storage engine's platform shim and of the
 * "devices" the tests run on.  Everything here is test-only code.
 *
 * Safety: nothing in this file (or anywhere in the harness) opens a raw disk or
 * volume.  Every "disk" is a memory buffer or an ordinary file inside a scratch
 * directory that the harness deletes (files are also opened delete-on-close, so
 * they disappear even if the process dies).
 */
#ifndef TEST_PLATFORM_H
#define TEST_PLATFORM_H

#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>

#include "dmsfz_ctl.h"
#include "dmsfz_engine.h"
#include "test_framework.h"

/* ------------------------------------------------------------------------ */
/* Platform shim with accounting and fault injection                         */
/* ------------------------------------------------------------------------ */

typedef struct tp_env {
    dmsfz_platform plat;

    volatile LONG64 live_allocs;     /* allocations (incl. locks) not yet freed */
    volatile LONG64 live_bytes;
    volatile LONG64 peak_bytes;
    volatile LONG64 attempts;        /* allocation attempts, failed ones included */
    volatile LONG64 failed;          /* injected failures */
    volatile LONG64 bad_frees;       /* free() with wrong size/tag/corrupt header */
    volatile LONG64 order_violations;/* lock ordering violations seen */
    volatile LONG64 lock_seq;

    /* Fault injection.  Set while no request is running. */
    LONG64 fail_every;               /* > 0: every Nth attempt fails */
    LONG64 fail_at;                  /* > 0: attempt number fail_at fails (absolute) */
    LONG64 fail_from;                /* > 0: every attempt >= fail_from fails */

    int lock_check;                  /* verify the documented lock order */
    int use_clock;                   /* provide now_ns */
} tp_env;

void tp_env_init(tp_env *env, int lock_check, int use_clock);
void tp_env_clear_faults(tp_env *env);
/* Number of attempts made so far (use before/after to size a sweep). */
LONG64 tp_env_attempts(const tp_env *env);
/* Returns 0 when nothing leaked and nothing was misused; prints details otherwise. */
int tp_env_check_clean(const tp_env *env, const char *what);

uint64_t tp_now_ns(void *context);

/* ------------------------------------------------------------------------ */
/* Memory-backed file with torn-write / failure / out-of-space injection     */
/* ------------------------------------------------------------------------ */

typedef struct tp_memfile {
    uint8_t *data;
    size_t size;
    size_t cap;
    SRWLOCK lock;

    volatile LONG64 reads;
    volatile LONG64 writes;
    volatile LONG64 flushes;

    /* Injection (1-based call numbers, counted from creation). */
    LONG64 fail_write_at;
    LONG64 fail_write_every;
    LONG64 fail_read_at;
    LONG64 fail_flush_at;
    LONG64 tear_at;                  /* this write is torn ... */
    size_t tear_bytes;               /* ... only this many bytes reach the medium */
    int tear_fill;                   /* -1: rest keeps old content, else fill byte */
    int fail_all_reads;
    int fail_all_writes;
    int fail_all_flushes;
    int fail_get_size;
    int fail_set_size;
    uint64_t max_size;               /* 0 = unlimited; extending beyond -> OVERLAY_FULL */
    dmsfz_status write_error;        /* status of injected write failures */
} tp_memfile;

int tp_memfile_init(tp_memfile *f, size_t initial_size);
void tp_memfile_destroy(tp_memfile *f);
dmsfz_file_ops tp_memfile_ops(tp_memfile *f);
void tp_memfile_clear_faults(tp_memfile *f);
/* Next write call number + `n` fails / is torn (n == 1: the very next write). */
void tp_memfile_fail_write_in(tp_memfile *f, LONG64 n);
void tp_memfile_tear_write_in(tp_memfile *f, LONG64 n, size_t bytes, int fill);

/* ------------------------------------------------------------------------ */
/* Ordinary file via Win32 (positional I/O)                                  */
/* ------------------------------------------------------------------------ */

typedef struct tp_winfile {
    HANDLE h;
    int read_only;
    char path[MAX_PATH];
    volatile LONG64 reads;
    volatile LONG64 writes;
    volatile LONG64 flushes;
} tp_winfile;

#define TP_FILE_CREATE   0x1   /* create/truncate; delete on close */
#define TP_FILE_READONLY 0x2   /* open existing, read only */

int tp_winfile_open(tp_winfile *f, const char *path, unsigned flags);
void tp_winfile_close(tp_winfile *f);
dmsfz_file_ops tp_winfile_ops(tp_winfile *f);
/* "<tf_tmpdir>\<name>" */
void tp_tmp_path(char *out, size_t cap, const char *name);

/* ------------------------------------------------------------------------ */
/* Base devices (read only)                                                  */
/* ------------------------------------------------------------------------ */

enum { TP_BASE_MEM = 0, TP_BASE_SYNTH = 1, TP_BASE_FILE = 2 };

typedef struct tp_base {
    int kind;
    uint64_t size;
    uint64_t seed;
    uint8_t *mem;            /* TP_BASE_MEM: VirtualAlloc'ed, then PAGE_READONLY */
    tp_winfile owner;        /* TP_BASE_FILE: keeps the temp file alive */
    tp_winfile file;         /* TP_BASE_FILE: the read-only handle the engine uses */

    volatile LONG64 reads;
    volatile LONG64 bytes_read;
    LONG64 fail_at;          /* 1-based read number that fails */
    LONG64 fail_every;
    LONG64 fail_from;
} tp_base;

int tp_base_init(tp_base *b, int kind, uint64_t size, uint64_t seed, const char *file_name);
void tp_base_destroy(tp_base *b);
dmsfz_base_ops tp_base_ops(tp_base *b);
void tp_base_clear_faults(tp_base *b);
/* SHA-256 over the whole image (MEM and FILE only). */
void tp_base_hash(tp_base *b, uint8_t out[32]);
/* Pristine copy of a MEM/FILE image into a caller buffer of b->size bytes. */
int tp_base_copy(tp_base *b, uint8_t *dst);

/* ------------------------------------------------------------------------ */
/* Helpers                                                                   */
/* ------------------------------------------------------------------------ */

/* Deterministic content of byte range [offset, offset+len) for a given seed. */
void tp_pattern(uint64_t seed, uint64_t offset, void *buf, size_t len);

typedef struct tp_sha256 {
    uint32_t h[8];
    uint64_t total;
    uint8_t buf[64];
    size_t used;
} tp_sha256;

void tp_sha256_init(tp_sha256 *c);
void tp_sha256_update(tp_sha256 *c, const void *data, size_t len);
void tp_sha256_final(tp_sha256 *c, uint8_t out[32]);
void tp_sha256_buf(const void *data, size_t len, uint8_t out[32]);

/* Starts a thread; returns NULL on failure. */
HANDLE tp_thread_start(unsigned (__stdcall *fn)(void *), void *arg);
void tp_thread_join_all(HANDLE *threads, int count);

#endif /* TEST_PLATFORM_H */
