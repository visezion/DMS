/* User-mode platform shim and test devices.  See test_platform.h. */
#include "test_platform.h"

#include <process.h>
#include <stdlib.h>
#include <string.h>

/* ------------------------------------------------------------------------ */
/* Allocation tracking and fault injection                                   */
/* ------------------------------------------------------------------------ */

#define TP_HDR_SIZE 32u
#define TP_HDR_MAGIC 0xA110C8EDu

typedef struct tp_hdr {
    size_t size;
    uint32_t tag;
    uint32_t magic;
    uint8_t pad[16];
} tp_hdr;

_Static_assert(sizeof(tp_hdr) == TP_HDR_SIZE, "allocation header must be 32 bytes");

static LONG64 g_qpc_freq = 0;

uint64_t tp_now_ns(void *context)
{
    LARGE_INTEGER c;
    uint64_t ticks;
    uint64_t freq = (uint64_t)g_qpc_freq;

    (void)context;
    QueryPerformanceCounter(&c);
    ticks = (uint64_t)c.QuadPart;
    return (ticks / freq) * 1000000000ull + (ticks % freq) * 1000000000ull / freq;
}

static int tp_should_fail(tp_env *env)
{
    LONG64 n = InterlockedIncrement64(&env->attempts);
    int fail = (env->fail_every > 0 && (n % env->fail_every) == 0) ||
               (env->fail_at > 0 && n == env->fail_at) ||
               (env->fail_from > 0 && n >= env->fail_from);
    if (fail) {
        InterlockedIncrement64(&env->failed);
    }
    return fail;
}

static void *tp_alloc(void *context, size_t size, uint32_t tag)
{
    tp_env *env = (tp_env *)context;
    tp_hdr *h;
    LONG64 live;
    LONG64 peak;

    if (tp_should_fail(env)) {
        return NULL;
    }
    h = (tp_hdr *)malloc(size + TP_HDR_SIZE);
    if (h == NULL) {
        return NULL;
    }
    h->size = size;
    h->tag = tag;
    h->magic = TP_HDR_MAGIC;
    /* The core must never assume allocations are zeroed: poison them. */
    memset((uint8_t *)h + TP_HDR_SIZE, 0xCD, size);

    InterlockedIncrement64(&env->live_allocs);
    live = InterlockedAdd64(&env->live_bytes, (LONG64)size);
    do {
        peak = env->peak_bytes;
    } while (live > peak && InterlockedCompareExchange64(&env->peak_bytes, live, peak) != peak);
    return (uint8_t *)h + TP_HDR_SIZE;
}

static void tp_free(void *context, void *ptr, size_t size, uint32_t tag)
{
    tp_env *env = (tp_env *)context;
    tp_hdr *h;

    if (ptr == NULL) {
        return;
    }
    h = (tp_hdr *)((uint8_t *)ptr - TP_HDR_SIZE);
    if (h->magic != TP_HDR_MAGIC || h->size != size || h->tag != tag) {
        InterlockedIncrement64(&env->bad_frees);
        return; /* do not touch a block we cannot trust */
    }
    h->magic = 0xDEADDEADu;
    memset(ptr, 0xDD, size);
    InterlockedDecrement64(&env->live_allocs);
    InterlockedAdd64(&env->live_bytes, -(LONG64)size);
    free(h);
}

/* ---- locks ----------------------------------------------------------------- */

typedef struct tp_lock {
    SRWLOCK srw;
    uint64_t id;
} tp_lock;

#define TP_MAX_HELD 128
static __declspec(thread) const tp_lock *t_held[TP_MAX_HELD];
static __declspec(thread) int t_nheld;

static void *tp_lock_create(void *context, dmsfz_lock_kind kind)
{
    tp_env *env = (tp_env *)context;
    tp_lock *l;

    (void)kind;
    l = (tp_lock *)tp_alloc(env, sizeof(*l), DMSFZ_MAKE_TAG('T', 'l', 'c', 'k'));
    if (l == NULL) {
        return NULL;
    }
    InitializeSRWLock(&l->srw);
    l->id = (uint64_t)InterlockedIncrement64(&env->lock_seq);
    return l;
}

static void tp_lock_destroy(void *context, void *lock)
{
    tp_free(context, lock, sizeof(tp_lock), DMSFZ_MAKE_TAG('T', 'l', 'c', 'k'));
}

static void note_acquire(tp_env *env, const tp_lock *l)
{
    if (!env->lock_check) {
        return;
    }
    /* Documented order: stripes ascending, then the allocator lock. */
    if (t_nheld > 0 && t_nheld <= TP_MAX_HELD && t_held[t_nheld - 1]->id >= l->id) {
        InterlockedIncrement64(&env->order_violations);
    }
    if (t_nheld < TP_MAX_HELD) {
        t_held[t_nheld] = l;
    } else {
        InterlockedIncrement64(&env->order_violations);
    }
    t_nheld++;
}

static void note_release(tp_env *env, const tp_lock *l)
{
    if (!env->lock_check) {
        return;
    }
    if (t_nheld > 0 && t_nheld <= TP_MAX_HELD && t_held[t_nheld - 1] == l) {
        t_nheld--;
    } else {
        InterlockedIncrement64(&env->order_violations); /* non-LIFO release */
        if (t_nheld > 0) {
            t_nheld--;
        }
    }
}

static void tp_acquire_shared(void *context, void *lock)
{
    tp_env *env = (tp_env *)context;
    tp_lock *l = (tp_lock *)lock;
    AcquireSRWLockShared(&l->srw);
    note_acquire(env, l);
}

static void tp_release_shared(void *context, void *lock)
{
    tp_env *env = (tp_env *)context;
    tp_lock *l = (tp_lock *)lock;
    note_release(env, l);
    ReleaseSRWLockShared(&l->srw);
}

static void tp_acquire_exclusive(void *context, void *lock)
{
    tp_env *env = (tp_env *)context;
    tp_lock *l = (tp_lock *)lock;
    AcquireSRWLockExclusive(&l->srw);
    note_acquire(env, l);
}

static void tp_release_exclusive(void *context, void *lock)
{
    tp_env *env = (tp_env *)context;
    tp_lock *l = (tp_lock *)lock;
    note_release(env, l);
    ReleaseSRWLockExclusive(&l->srw);
}

void tp_env_init(tp_env *env, int lock_check, int use_clock)
{
    LARGE_INTEGER f;

    memset(env, 0, sizeof(*env));
    if (g_qpc_freq == 0) {
        QueryPerformanceFrequency(&f);
        g_qpc_freq = f.QuadPart;
    }
    env->lock_check = lock_check;
    env->use_clock = use_clock;
    env->plat.context = env;
    env->plat.alloc = tp_alloc;
    env->plat.free = tp_free;
    env->plat.lock_create = tp_lock_create;
    env->plat.lock_destroy = tp_lock_destroy;
    env->plat.lock_acquire_shared = tp_acquire_shared;
    env->plat.lock_release_shared = tp_release_shared;
    env->plat.lock_acquire_exclusive = tp_acquire_exclusive;
    env->plat.lock_release_exclusive = tp_release_exclusive;
    env->plat.now_ns = use_clock ? tp_now_ns : NULL;
}

void tp_env_clear_faults(tp_env *env)
{
    env->fail_every = 0;
    env->fail_at = 0;
    env->fail_from = 0;
}

LONG64 tp_env_attempts(const tp_env *env)
{
    return env->attempts;
}

int tp_env_check_clean(const tp_env *env, const char *what)
{
    int bad = 0;

    if (env->live_allocs != 0 || env->live_bytes != 0) {
        printf("    LEAK (%s): %lld allocations / %lld bytes still live\n", what,
               (long long)env->live_allocs, (long long)env->live_bytes);
        bad = 1;
    }
    if (env->bad_frees != 0) {
        printf("    BAD FREE (%s): %lld frees with wrong size/tag/header\n", what,
               (long long)env->bad_frees);
        bad = 1;
    }
    if (env->order_violations != 0) {
        printf("    LOCK ORDER (%s): %lld violations\n", what, (long long)env->order_violations);
        bad = 1;
    }
    return bad;
}

/* ------------------------------------------------------------------------ */
/* Memory-backed file                                                        */
/* ------------------------------------------------------------------------ */

int tp_memfile_init(tp_memfile *f, size_t initial_size)
{
    memset(f, 0, sizeof(*f));
    InitializeSRWLock(&f->lock);
    f->write_error = DMSFZ_STATUS_OVERLAY_IO_ERROR;
    f->tear_fill = -1;
    f->cap = initial_size > 4096u ? initial_size : 4096u;
    f->data = (uint8_t *)calloc(1, f->cap);
    if (f->data == NULL) {
        return 0;
    }
    f->size = initial_size;
    return 1;
}

void tp_memfile_destroy(tp_memfile *f)
{
    free(f->data);
    f->data = NULL;
    f->size = 0;
    f->cap = 0;
}

void tp_memfile_clear_faults(tp_memfile *f)
{
    f->fail_write_at = 0;
    f->fail_write_every = 0;
    f->fail_read_at = 0;
    f->fail_flush_at = 0;
    f->tear_at = 0;
    f->tear_bytes = 0;
    f->tear_fill = -1;
    f->fail_all_reads = 0;
    f->fail_all_writes = 0;
    f->fail_all_flushes = 0;
    f->fail_get_size = 0;
    f->fail_set_size = 0;
    f->max_size = 0;
}

void tp_memfile_fail_write_in(tp_memfile *f, LONG64 n)
{
    f->fail_write_at = f->writes + n;
}

void tp_memfile_tear_write_in(tp_memfile *f, LONG64 n, size_t bytes, int fill)
{
    f->tear_at = f->writes + n;
    f->tear_bytes = bytes;
    f->tear_fill = fill;
}

static int mf_reserve(tp_memfile *f, size_t need)
{
    if (need > f->cap) {
        size_t ncap = f->cap * 2u;
        uint8_t *nd;
        if (ncap < need) {
            ncap = need;
        }
        nd = (uint8_t *)realloc(f->data, ncap);
        if (nd == NULL) {
            return 0;
        }
        memset(nd + f->cap, 0, ncap - f->cap);
        f->data = nd;
        f->cap = ncap;
    }
    return 1;
}

static dmsfz_status mf_read(void *context, uint64_t offset, void *buffer, size_t length)
{
    tp_memfile *f = (tp_memfile *)context;
    LONG64 n = InterlockedIncrement64(&f->reads);

    if (f->fail_all_reads || (f->fail_read_at > 0 && n == f->fail_read_at)) {
        return DMSFZ_STATUS_OVERLAY_IO_ERROR;
    }
    AcquireSRWLockShared(&f->lock);
    if (offset > f->size || (uint64_t)length > f->size - offset) {
        ReleaseSRWLockShared(&f->lock);
        return DMSFZ_STATUS_OVERLAY_IO_ERROR;
    }
    memcpy(buffer, f->data + offset, length);
    ReleaseSRWLockShared(&f->lock);
    return DMSFZ_STATUS_OK;
}

static dmsfz_status mf_write(void *context, uint64_t offset, const void *buffer, size_t length)
{
    tp_memfile *f = (tp_memfile *)context;
    LONG64 n = InterlockedIncrement64(&f->writes);
    int torn;
    size_t effective;
    uint64_t end;

    if (f->fail_all_writes || (f->fail_write_at > 0 && n == f->fail_write_at) ||
        (f->fail_write_every > 0 && (n % f->fail_write_every) == 0)) {
        return f->write_error;
    }
    torn = f->tear_at > 0 && n == f->tear_at;
    effective = torn && f->tear_bytes < length ? f->tear_bytes : length;
    end = offset + length;
    if (end < offset) {
        return DMSFZ_STATUS_OVERLAY_IO_ERROR;
    }

    AcquireSRWLockExclusive(&f->lock);
    if (f->max_size != 0 && end > f->max_size) {
        ReleaseSRWLockExclusive(&f->lock); /* out of space: nothing is written */
        return DMSFZ_STATUS_OVERLAY_FULL;
    }
    {
        size_t extent = (size_t)offset + (torn && f->tear_fill >= 0 ? length : effective);
        if (!mf_reserve(f, extent)) {
            ReleaseSRWLockExclusive(&f->lock);
            return DMSFZ_STATUS_OVERLAY_IO_ERROR;
        }
        if (extent > f->size) {
            memset(f->data + f->size, 0, extent - f->size);
            f->size = extent;
        }
    }
    memcpy(f->data + offset, buffer, effective);
    if (torn && effective < length && f->tear_fill >= 0) {
        memset(f->data + offset + effective, f->tear_fill, length - effective);
    }
    ReleaseSRWLockExclusive(&f->lock);

    return (torn && effective < length) ? f->write_error : DMSFZ_STATUS_OK;
}

static dmsfz_status mf_flush(void *context)
{
    tp_memfile *f = (tp_memfile *)context;
    LONG64 n = InterlockedIncrement64(&f->flushes);

    if (f->fail_all_flushes || (f->fail_flush_at > 0 && n == f->fail_flush_at)) {
        return DMSFZ_STATUS_OVERLAY_IO_ERROR;
    }
    return DMSFZ_STATUS_OK;
}

static dmsfz_status mf_get_size(void *context, uint64_t *size)
{
    tp_memfile *f = (tp_memfile *)context;

    if (f->fail_get_size) {
        return DMSFZ_STATUS_OVERLAY_IO_ERROR;
    }
    AcquireSRWLockShared(&f->lock);
    *size = f->size;
    ReleaseSRWLockShared(&f->lock);
    return DMSFZ_STATUS_OK;
}

static dmsfz_status mf_set_size(void *context, uint64_t size)
{
    tp_memfile *f = (tp_memfile *)context;

    if (f->fail_set_size) {
        return DMSFZ_STATUS_OVERLAY_IO_ERROR;
    }
    AcquireSRWLockExclusive(&f->lock);
    if (size > f->size) {
        if (!mf_reserve(f, (size_t)size)) {
            ReleaseSRWLockExclusive(&f->lock);
            return DMSFZ_STATUS_OVERLAY_IO_ERROR;
        }
        memset(f->data + f->size, 0, (size_t)size - f->size);
    }
    f->size = (size_t)size;
    ReleaseSRWLockExclusive(&f->lock);
    return DMSFZ_STATUS_OK;
}

dmsfz_file_ops tp_memfile_ops(tp_memfile *f)
{
    dmsfz_file_ops ops;
    ops.context = f;
    ops.read = mf_read;
    ops.write = mf_write;
    ops.flush = mf_flush;
    ops.get_size = mf_get_size;
    ops.set_size = mf_set_size;
    return ops;
}

/* ------------------------------------------------------------------------ */
/* Win32 file                                                                */
/* ------------------------------------------------------------------------ */

void tp_tmp_path(char *out, size_t cap, const char *name)
{
    snprintf(out, cap, "%s\\%s", tf_tmpdir, name);
}

int tp_winfile_open(tp_winfile *f, const char *path, unsigned flags)
{
    DWORD access = GENERIC_READ;
    DWORD share = FILE_SHARE_READ | FILE_SHARE_WRITE | FILE_SHARE_DELETE;
    DWORD disp;
    DWORD attrs = FILE_ATTRIBUTE_NORMAL;

    memset(f, 0, sizeof(*f));
    f->h = INVALID_HANDLE_VALUE;
    snprintf(f->path, sizeof(f->path), "%s", path);

    if (flags & TP_FILE_READONLY) {
        f->read_only = 1;
        disp = OPEN_EXISTING;
    } else {
        access |= GENERIC_WRITE | DELETE;
        disp = (flags & TP_FILE_CREATE) ? CREATE_ALWAYS : OPEN_EXISTING;
        if (flags & TP_FILE_CREATE) {
            attrs |= FILE_FLAG_DELETE_ON_CLOSE; /* scratch file: gone when closed */
        }
    }
    f->h = CreateFileA(path, access, share, NULL, disp, attrs, NULL);
    if (f->h == INVALID_HANDLE_VALUE) {
        /* Name the cause, so a host problem (antivirus denial, full disk, sharing violation) is not
           mistaken for an engine defect when a rig fails to set up. */
        DWORD err = GetLastError();
        tf_note("CreateFileA failed for %s: Win32 error %lu", path, (unsigned long)err);
        return 0;
    }
    return 1;
}

void tp_winfile_close(tp_winfile *f)
{
    if (f->h != INVALID_HANDLE_VALUE && f->h != NULL) {
        CloseHandle(f->h);
    }
    f->h = INVALID_HANDLE_VALUE;
}

static dmsfz_status wf_read(void *context, uint64_t offset, void *buffer, size_t length)
{
    tp_winfile *f = (tp_winfile *)context;
    uint8_t *p = (uint8_t *)buffer;

    InterlockedIncrement64(&f->reads);
    while (length > 0) {
        DWORD want = length > (1u << 30) ? (1u << 30) : (DWORD)length;
        DWORD got = 0;
        OVERLAPPED ov;

        memset(&ov, 0, sizeof(ov));
        ov.Offset = (DWORD)(offset & 0xFFFFFFFFu);
        ov.OffsetHigh = (DWORD)(offset >> 32);
        if (!ReadFile(f->h, p, want, &got, &ov) || got == 0) {
            return DMSFZ_STATUS_OVERLAY_IO_ERROR; /* includes reading past EOF */
        }
        p += got;
        offset += got;
        length -= got;
    }
    return DMSFZ_STATUS_OK;
}

static dmsfz_status wf_write(void *context, uint64_t offset, const void *buffer, size_t length)
{
    tp_winfile *f = (tp_winfile *)context;
    const uint8_t *p = (const uint8_t *)buffer;

    InterlockedIncrement64(&f->writes);
    while (length > 0) {
        DWORD want = length > (1u << 30) ? (1u << 30) : (DWORD)length;
        DWORD done = 0;
        OVERLAPPED ov;

        memset(&ov, 0, sizeof(ov));
        ov.Offset = (DWORD)(offset & 0xFFFFFFFFu);
        ov.OffsetHigh = (DWORD)(offset >> 32);
        if (!WriteFile(f->h, p, want, &done, &ov) || done == 0) {
            return GetLastError() == ERROR_DISK_FULL ? DMSFZ_STATUS_OVERLAY_FULL
                                                     : DMSFZ_STATUS_OVERLAY_IO_ERROR;
        }
        p += done;
        offset += done;
        length -= done;
    }
    return DMSFZ_STATUS_OK;
}

static dmsfz_status wf_flush(void *context)
{
    tp_winfile *f = (tp_winfile *)context;

    InterlockedIncrement64(&f->flushes);
    return FlushFileBuffers(f->h) ? DMSFZ_STATUS_OK : DMSFZ_STATUS_OVERLAY_IO_ERROR;
}

static dmsfz_status wf_get_size(void *context, uint64_t *size)
{
    tp_winfile *f = (tp_winfile *)context;
    LARGE_INTEGER s;

    if (!GetFileSizeEx(f->h, &s)) {
        return DMSFZ_STATUS_OVERLAY_IO_ERROR;
    }
    *size = (uint64_t)s.QuadPart;
    return DMSFZ_STATUS_OK;
}

static dmsfz_status wf_set_size(void *context, uint64_t size)
{
    tp_winfile *f = (tp_winfile *)context;
    FILE_END_OF_FILE_INFO info;

    info.EndOfFile.QuadPart = (LONGLONG)size;
    return SetFileInformationByHandle(f->h, FileEndOfFileInfo, &info, sizeof(info))
               ? DMSFZ_STATUS_OK
               : DMSFZ_STATUS_OVERLAY_IO_ERROR;
}

dmsfz_file_ops tp_winfile_ops(tp_winfile *f)
{
    dmsfz_file_ops ops;
    ops.context = f;
    ops.read = wf_read;
    ops.write = f->read_only ? NULL : wf_write;
    ops.flush = wf_flush;
    ops.get_size = wf_get_size;
    ops.set_size = f->read_only ? NULL : wf_set_size;
    return ops;
}

/* ------------------------------------------------------------------------ */
/* Pattern                                                                   */
/* ------------------------------------------------------------------------ */

static uint64_t mix64(uint64_t x)
{
    x += 0x9E3779B97F4A7C15ull;
    x = (x ^ (x >> 30)) * 0xBF58476D1CE4E5B9ull;
    x = (x ^ (x >> 27)) * 0x94D049BB133111EBull;
    return x ^ (x >> 31);
}

void tp_pattern(uint64_t seed, uint64_t offset, void *buf, size_t len)
{
    uint8_t *p = (uint8_t *)buf;
    uint64_t w = offset >> 3;
    unsigned skip = (unsigned)(offset & 7u);

    while (len > 0) {
        uint64_t v = mix64(seed ^ (w * 0xD6E8FEB86659FD93ull));
        unsigned n = 8u - skip;
        unsigned i;

        if (n > len) {
            n = (unsigned)len;
        }
        for (i = 0; i < n; i++) {
            p[i] = (uint8_t)(v >> ((skip + i) * 8u));
        }
        p += n;
        len -= n;
        w++;
        skip = 0;
    }
}

/* ------------------------------------------------------------------------ */
/* SHA-256                                                                   */
/* ------------------------------------------------------------------------ */

static const uint32_t k256[64] = {
    0x428a2f98u, 0x71374491u, 0xb5c0fbcfu, 0xe9b5dba5u, 0x3956c25bu, 0x59f111f1u, 0x923f82a4u, 0xab1c5ed5u,
    0xd807aa98u, 0x12835b01u, 0x243185beu, 0x550c7dc3u, 0x72be5d74u, 0x80deb1feu, 0x9bdc06a7u, 0xc19bf174u,
    0xe49b69c1u, 0xefbe4786u, 0x0fc19dc6u, 0x240ca1ccu, 0x2de92c6fu, 0x4a7484aau, 0x5cb0a9dcu, 0x76f988dau,
    0x983e5152u, 0xa831c66du, 0xb00327c8u, 0xbf597fc7u, 0xc6e00bf3u, 0xd5a79147u, 0x06ca6351u, 0x14292967u,
    0x27b70a85u, 0x2e1b2138u, 0x4d2c6dfcu, 0x53380d13u, 0x650a7354u, 0x766a0abbu, 0x81c2c92eu, 0x92722c85u,
    0xa2bfe8a1u, 0xa81a664bu, 0xc24b8b70u, 0xc76c51a3u, 0xd192e819u, 0xd6990624u, 0xf40e3585u, 0x106aa070u,
    0x19a4c116u, 0x1e376c08u, 0x2748774cu, 0x34b0bcb5u, 0x391c0cb3u, 0x4ed8aa4au, 0x5b9cca4fu, 0x682e6ff3u,
    0x748f82eeu, 0x78a5636fu, 0x84c87814u, 0x8cc70208u, 0x90befffau, 0xa4506cebu, 0xbef9a3f7u, 0xc67178f2u
};

#define ROR32(x, n) (((x) >> (n)) | ((x) << (32 - (n))))

static void sha256_block(uint32_t h[8], const uint8_t *p)
{
    uint32_t w[64];
    uint32_t a, b, c, d, e, f, g, hh;
    int i;

    for (i = 0; i < 16; i++) {
        w[i] = ((uint32_t)p[i * 4] << 24) | ((uint32_t)p[i * 4 + 1] << 16) |
               ((uint32_t)p[i * 4 + 2] << 8) | (uint32_t)p[i * 4 + 3];
    }
    for (i = 16; i < 64; i++) {
        uint32_t s0 = ROR32(w[i - 15], 7) ^ ROR32(w[i - 15], 18) ^ (w[i - 15] >> 3);
        uint32_t s1 = ROR32(w[i - 2], 17) ^ ROR32(w[i - 2], 19) ^ (w[i - 2] >> 10);
        w[i] = w[i - 16] + s0 + w[i - 7] + s1;
    }
    a = h[0]; b = h[1]; c = h[2]; d = h[3]; e = h[4]; f = h[5]; g = h[6]; hh = h[7];
    for (i = 0; i < 64; i++) {
        uint32_t S1 = ROR32(e, 6) ^ ROR32(e, 11) ^ ROR32(e, 25);
        uint32_t ch = (e & f) ^ (~e & g);
        uint32_t t1 = hh + S1 + ch + k256[i] + w[i];
        uint32_t S0 = ROR32(a, 2) ^ ROR32(a, 13) ^ ROR32(a, 22);
        uint32_t mj = (a & b) ^ (a & c) ^ (b & c);
        uint32_t t2 = S0 + mj;
        hh = g; g = f; f = e; e = d + t1; d = c; c = b; b = a; a = t1 + t2;
    }
    h[0] += a; h[1] += b; h[2] += c; h[3] += d; h[4] += e; h[5] += f; h[6] += g; h[7] += hh;
}

void tp_sha256_init(tp_sha256 *c)
{
    static const uint32_t init[8] = { 0x6a09e667u, 0xbb67ae85u, 0x3c6ef372u, 0xa54ff53au,
                                      0x510e527fu, 0x9b05688cu, 0x1f83d9abu, 0x5be0cd19u };
    memcpy(c->h, init, sizeof(init));
    c->total = 0;
    c->used = 0;
}

void tp_sha256_update(tp_sha256 *c, const void *data, size_t len)
{
    const uint8_t *p = (const uint8_t *)data;

    c->total += len;
    if (c->used > 0) {
        size_t take = 64u - c->used;
        if (take > len) {
            take = len;
        }
        memcpy(c->buf + c->used, p, take);
        c->used += take;
        p += take;
        len -= take;
        if (c->used == 64u) {
            sha256_block(c->h, c->buf);
            c->used = 0;
        }
    }
    while (len >= 64u) {
        sha256_block(c->h, p);
        p += 64;
        len -= 64u;
    }
    if (len > 0) {
        memcpy(c->buf, p, len);
        c->used = len;
    }
}

void tp_sha256_final(tp_sha256 *c, uint8_t out[32])
{
    uint64_t bits = c->total * 8u;
    uint8_t pad[72];
    size_t padlen = (c->used < 56u) ? (56u - c->used) : (120u - c->used);
    int i;

    memset(pad, 0, sizeof(pad));
    pad[0] = 0x80;
    for (i = 0; i < 8; i++) {
        pad[padlen + (size_t)i] = (uint8_t)(bits >> (56 - 8 * i));
    }
    tp_sha256_update(c, pad, padlen + 8u);
    for (i = 0; i < 8; i++) {
        out[i * 4] = (uint8_t)(c->h[i] >> 24);
        out[i * 4 + 1] = (uint8_t)(c->h[i] >> 16);
        out[i * 4 + 2] = (uint8_t)(c->h[i] >> 8);
        out[i * 4 + 3] = (uint8_t)c->h[i];
    }
}

void tp_sha256_buf(const void *data, size_t len, uint8_t out[32])
{
    tp_sha256 c;
    tp_sha256_init(&c);
    tp_sha256_update(&c, data, len);
    tp_sha256_final(&c, out);
}

/* ------------------------------------------------------------------------ */
/* Base devices                                                              */
/* ------------------------------------------------------------------------ */

static dmsfz_status base_read(void *context, uint64_t offset, void *buffer, size_t length)
{
    tp_base *b = (tp_base *)context;
    LONG64 n = InterlockedIncrement64(&b->reads);

    if ((b->fail_at > 0 && n == b->fail_at) || (b->fail_every > 0 && (n % b->fail_every) == 0) ||
        (b->fail_from > 0 && n >= b->fail_from)) {
        return DMSFZ_STATUS_BASE_IO_ERROR;
    }
    if (offset > b->size || (uint64_t)length > b->size - offset) {
        return DMSFZ_STATUS_BASE_IO_ERROR;
    }
    InterlockedAdd64(&b->bytes_read, (LONG64)length);
    switch (b->kind) {
    case TP_BASE_MEM:
        memcpy(buffer, b->mem + offset, length);
        return DMSFZ_STATUS_OK;
    case TP_BASE_SYNTH:
        tp_pattern(b->seed, offset, buffer, length);
        return DMSFZ_STATUS_OK;
    default: {
        dmsfz_file_ops ops = tp_winfile_ops(&b->file);
        return ops.read(ops.context, offset, buffer, length) == DMSFZ_STATUS_OK
                   ? DMSFZ_STATUS_OK
                   : DMSFZ_STATUS_BASE_IO_ERROR;
    }
    }
}

int tp_base_init(tp_base *b, int kind, uint64_t size, uint64_t seed, const char *file_name)
{
    memset(b, 0, sizeof(*b));
    b->kind = kind;
    b->size = size;
    b->seed = seed;
    b->owner.h = INVALID_HANDLE_VALUE;
    b->file.h = INVALID_HANDLE_VALUE;

    if (kind == TP_BASE_MEM) {
        DWORD old;

        b->mem = (uint8_t *)VirtualAlloc(NULL, (SIZE_T)size, MEM_RESERVE | MEM_COMMIT, PAGE_READWRITE);
        if (b->mem == NULL) {
            return 0;
        }
        tp_pattern(seed, 0, b->mem, (size_t)size);
        /* From here on any write to the baseline faults immediately. */
        if (!VirtualProtect(b->mem, (SIZE_T)size, PAGE_READONLY, &old)) {
            return 0;
        }
    } else if (kind == TP_BASE_FILE) {
        char path[MAX_PATH];
        uint8_t *chunk;
        uint64_t off = 0;
        const size_t piece = 1u << 20;
        dmsfz_file_ops ops;

        tp_tmp_path(path, sizeof(path), file_name);
        if (!tp_winfile_open(&b->owner, path, TP_FILE_CREATE)) {
            return 0;
        }
        chunk = (uint8_t *)malloc(piece);
        if (chunk == NULL) {
            return 0;
        }
        ops = tp_winfile_ops(&b->owner);
        while (off < size) {
            size_t n = (size - off) < piece ? (size_t)(size - off) : piece;
            tp_pattern(seed, off, chunk, n);
            if (ops.write(ops.context, off, chunk, n) != DMSFZ_STATUS_OK) {
                DWORD err = GetLastError();
                tf_note("writing the base image %s failed at offset %llu: Win32 error %lu", path,
                        (unsigned long long)off, (unsigned long)err);
                free(chunk);
                return 0;
            }
            off += n;
        }
        free(chunk);
        /* The engine only ever sees a read-only handle. */
        if (!tp_winfile_open(&b->file, path, TP_FILE_READONLY)) {
            return 0;
        }
    }
    return 1;
}

void tp_base_destroy(tp_base *b)
{
    if (b->mem != NULL) {
        VirtualFree(b->mem, 0, MEM_RELEASE);
        b->mem = NULL;
    }
    tp_winfile_close(&b->file);
    tp_winfile_close(&b->owner); /* delete-on-close removes the scratch file */
}

dmsfz_base_ops tp_base_ops(tp_base *b)
{
    dmsfz_base_ops ops;
    ops.context = b;
    ops.read = base_read;
    return ops;
}

void tp_base_clear_faults(tp_base *b)
{
    b->fail_at = 0;
    b->fail_every = 0;
    b->fail_from = 0;
}

int tp_base_copy(tp_base *b, uint8_t *dst)
{
    if (b->kind == TP_BASE_MEM) {
        memcpy(dst, b->mem, (size_t)b->size);
        return 1;
    }
    if (b->kind == TP_BASE_FILE) {
        dmsfz_file_ops ops = tp_winfile_ops(&b->file);
        uint64_t off = 0;
        const size_t piece = 1u << 20;

        while (off < b->size) {
            size_t n = (b->size - off) < piece ? (size_t)(b->size - off) : piece;
            if (ops.read(ops.context, off, dst + off, n) != DMSFZ_STATUS_OK) {
                return 0;
            }
            off += n;
        }
        return 1;
    }
    return 0;
}

void tp_base_hash(tp_base *b, uint8_t out[32])
{
    tp_sha256 c;

    tp_sha256_init(&c);
    if (b->kind == TP_BASE_MEM) {
        tp_sha256_update(&c, b->mem, (size_t)b->size);
    } else if (b->kind == TP_BASE_FILE) {
        dmsfz_file_ops ops = tp_winfile_ops(&b->file);
        const size_t piece = 1u << 20;
        uint8_t *chunk = (uint8_t *)malloc(piece);
        uint64_t off = 0;

        if (chunk != NULL) {
            while (off < b->size) {
                size_t n = (b->size - off) < piece ? (size_t)(b->size - off) : piece;
                if (ops.read(ops.context, off, chunk, n) != DMSFZ_STATUS_OK) {
                    break;
                }
                tp_sha256_update(&c, chunk, n);
                off += n;
            }
            free(chunk);
        }
    }
    tp_sha256_final(&c, out);
}

/* ------------------------------------------------------------------------ */
/* Threads                                                                   */
/* ------------------------------------------------------------------------ */

HANDLE tp_thread_start(unsigned (__stdcall *fn)(void *), void *arg)
{
    uintptr_t h = _beginthreadex(NULL, 0, fn, arg, 0, NULL);
    return h == 0 ? NULL : (HANDLE)h;
}

void tp_thread_join_all(HANDLE *threads, int count)
{
    int i;
    for (i = 0; i < count; i++) {
        if (threads[i] != NULL) {
            WaitForSingleObject(threads[i], INFINITE);
            CloseHandle(threads[i]);
            threads[i] = NULL;
        }
    }
}
