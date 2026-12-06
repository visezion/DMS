/*
 * DMS Freeze storage engine micro-benchmark.
 *
 *   *** USER-MODE SIMULATION - NOT DRIVER PERFORMANCE. ***
 *
 * Measures the reference engine's cost per request when it runs in an ordinary
 * process on top of ordinary files (Win32 ReadFile/WriteFile through the OS file
 * cache) or memory, next to direct access to the same base image file.  There is
 * no storage stack, no IRPs, no paging I/O and no kernel locking here; the real
 * driver will have different (generally higher) per-request costs and will be
 * bound by the physical device, not by the OS cache.
 *
 * Every "disk" is a memory buffer or an ordinary file in a private scratch
 * directory under %TEMP% that is deleted at exit (files are opened
 * delete-on-close).  No raw disk, volume or device is ever opened.
 *
 *   dmsfz_bench.exe [--quick] [--size-mb N] [--no-scaling] [--tmpdir DIR]
 */
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>

#include <intrin.h>
#include <process.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "dmsfz_crc32c.h"
#include "dmsfz_ctl.h"
#include "dmsfz_engine.h"

/* ------------------------------------------------------------------------ */
/* Lean platform shim (no accounting)                                        */
/* ------------------------------------------------------------------------ */

static LONG64 g_qpc_freq;

static uint64_t now_ns(void *ctx)
{
    LARGE_INTEGER c;
    uint64_t t;
    (void)ctx;
    QueryPerformanceCounter(&c);
    t = (uint64_t)c.QuadPart;
    return (t / (uint64_t)g_qpc_freq) * 1000000000ull + (t % (uint64_t)g_qpc_freq) * 1000000000ull / (uint64_t)g_qpc_freq;
}

static void *p_alloc(void *ctx, size_t size, uint32_t tag)
{
    (void)ctx;
    (void)tag;
    return malloc(size);
}

static void p_free(void *ctx, void *ptr, size_t size, uint32_t tag)
{
    (void)ctx;
    (void)size;
    (void)tag;
    free(ptr);
}

static void *p_lock_create(void *ctx, dmsfz_lock_kind kind)
{
    SRWLOCK *l = (SRWLOCK *)malloc(sizeof(SRWLOCK));
    (void)ctx;
    (void)kind;
    if (l != NULL) {
        InitializeSRWLock(l);
    }
    return l;
}

static void p_lock_destroy(void *ctx, void *lock)
{
    (void)ctx;
    free(lock);
}

static void p_acq_sh(void *ctx, void *lock) { (void)ctx; AcquireSRWLockShared((SRWLOCK *)lock); }
static void p_rel_sh(void *ctx, void *lock) { (void)ctx; ReleaseSRWLockShared((SRWLOCK *)lock); }
static void p_acq_ex(void *ctx, void *lock) { (void)ctx; AcquireSRWLockExclusive((SRWLOCK *)lock); }
static void p_rel_ex(void *ctx, void *lock) { (void)ctx; ReleaseSRWLockExclusive((SRWLOCK *)lock); }

static dmsfz_platform make_platform(void)
{
    dmsfz_platform p;
    memset(&p, 0, sizeof(p));
    p.alloc = p_alloc;
    p.free = p_free;
    p.lock_create = p_lock_create;
    p.lock_destroy = p_lock_destroy;
    p.lock_acquire_shared = p_acq_sh;
    p.lock_release_shared = p_rel_sh;
    p.lock_acquire_exclusive = p_acq_ex;
    p.lock_release_exclusive = p_rel_ex;
    p.now_ns = NULL; /* the benchmark times each request itself */
    return p;
}

/* ------------------------------------------------------------------------ */
/* Files                                                                     */
/* ------------------------------------------------------------------------ */

typedef struct bfile {
    HANDLE h;
    char path[MAX_PATH];
} bfile;

static int bfile_open(bfile *f, const char *path, int create, int read_only)
{
    DWORD access = GENERIC_READ;
    DWORD share = FILE_SHARE_READ | FILE_SHARE_WRITE | FILE_SHARE_DELETE;
    DWORD attrs = FILE_ATTRIBUTE_NORMAL;
    DWORD disp = OPEN_EXISTING;

    snprintf(f->path, sizeof(f->path), "%s", path);
    if (!read_only) {
        access |= GENERIC_WRITE | DELETE;
    }
    if (create) {
        disp = CREATE_ALWAYS;
        attrs |= FILE_FLAG_DELETE_ON_CLOSE;
    }
    f->h = CreateFileA(path, access, share, NULL, disp, attrs, NULL);
    return f->h != INVALID_HANDLE_VALUE;
}

static void bfile_close(bfile *f)
{
    if (f->h != INVALID_HANDLE_VALUE) {
        CloseHandle(f->h);
        f->h = INVALID_HANDLE_VALUE;
    }
}

static dmsfz_status bf_read(void *ctx, uint64_t off, void *buf, size_t len)
{
    bfile *f = (bfile *)ctx;
    uint8_t *p = (uint8_t *)buf;
    while (len > 0) {
        DWORD got = 0;
        OVERLAPPED ov;
        memset(&ov, 0, sizeof(ov));
        ov.Offset = (DWORD)off;
        ov.OffsetHigh = (DWORD)(off >> 32);
        if (!ReadFile(f->h, p, (DWORD)len, &got, &ov) || got == 0) {
            return DMSFZ_STATUS_OVERLAY_IO_ERROR;
        }
        p += got;
        off += got;
        len -= got;
    }
    return DMSFZ_STATUS_OK;
}

static dmsfz_status bf_write(void *ctx, uint64_t off, const void *buf, size_t len)
{
    bfile *f = (bfile *)ctx;
    const uint8_t *p = (const uint8_t *)buf;
    while (len > 0) {
        DWORD done = 0;
        OVERLAPPED ov;
        memset(&ov, 0, sizeof(ov));
        ov.Offset = (DWORD)off;
        ov.OffsetHigh = (DWORD)(off >> 32);
        if (!WriteFile(f->h, p, (DWORD)len, &done, &ov) || done == 0) {
            return DMSFZ_STATUS_OVERLAY_IO_ERROR;
        }
        p += done;
        off += done;
        len -= done;
    }
    return DMSFZ_STATUS_OK;
}

static dmsfz_status bf_flush(void *ctx)
{
    return FlushFileBuffers(((bfile *)ctx)->h) ? DMSFZ_STATUS_OK : DMSFZ_STATUS_OVERLAY_IO_ERROR;
}

static dmsfz_status bf_get_size(void *ctx, uint64_t *size)
{
    LARGE_INTEGER s;
    if (!GetFileSizeEx(((bfile *)ctx)->h, &s)) {
        return DMSFZ_STATUS_OVERLAY_IO_ERROR;
    }
    *size = (uint64_t)s.QuadPart;
    return DMSFZ_STATUS_OK;
}

static dmsfz_status bf_set_size(void *ctx, uint64_t size)
{
    FILE_END_OF_FILE_INFO info;
    info.EndOfFile.QuadPart = (LONGLONG)size;
    return SetFileInformationByHandle(((bfile *)ctx)->h, FileEndOfFileInfo, &info, sizeof(info))
               ? DMSFZ_STATUS_OK
               : DMSFZ_STATUS_OVERLAY_IO_ERROR;
}

static dmsfz_file_ops bfile_ops(bfile *f)
{
    dmsfz_file_ops o;
    o.context = f;
    o.read = bf_read;
    o.write = bf_write;
    o.flush = bf_flush;
    o.get_size = bf_get_size;
    o.set_size = bf_set_size;
    return o;
}

/* Base device backed by a read-only file handle, or by a memory buffer. */
static dmsfz_status base_read_file(void *ctx, uint64_t off, void *buf, size_t len)
{
    return bf_read(ctx, off, buf, len) == DMSFZ_STATUS_OK ? DMSFZ_STATUS_OK : DMSFZ_STATUS_BASE_IO_ERROR;
}

typedef struct membase {
    const uint8_t *data;
    uint64_t size;
} membase;

static dmsfz_status base_read_mem(void *ctx, uint64_t off, void *buf, size_t len)
{
    const membase *m = (const membase *)ctx;
    if (off > m->size || len > m->size - off) {
        return DMSFZ_STATUS_BASE_IO_ERROR;
    }
    memcpy(buf, m->data + off, len);
    return DMSFZ_STATUS_OK;
}

/* ------------------------------------------------------------------------ */
/* Random numbers and statistics                                             */
/* ------------------------------------------------------------------------ */

static uint64_t rng_next(uint64_t *s)
{
    uint64_t z = (*s += 0x9E3779B97F4A7C15ull);
    z = (z ^ (z >> 30)) * 0xBF58476D1CE4E5B9ull;
    z = (z ^ (z >> 27)) * 0x94D049BB133111EBull;
    return z ^ (z >> 31);
}

static int cmp_u32(const void *a, const void *b)
{
    uint32_t x = *(const uint32_t *)a;
    uint32_t y = *(const uint32_t *)b;
    return x < y ? -1 : (x > y ? 1 : 0);
}

typedef struct result {
    uint64_t ops;
    uint64_t bytes;
    double seconds;
    double avg_us;
    double p50_us;
    double p99_us;
    double max_us;
    int failed;
} result;

/* ------------------------------------------------------------------------ */
/* Targets                                                                   */
/* ------------------------------------------------------------------------ */

typedef struct target {
    void *ctx;
    dmsfz_status (*read)(void *ctx, uint64_t off, void *buf, size_t len);
    dmsfz_status (*write)(void *ctx, uint64_t off, const void *buf, size_t len);
} target;

static dmsfz_status t_engine_read(void *ctx, uint64_t off, void *buf, size_t len)
{
    return dmsfz_engine_read((dmsfz_engine *)ctx, off, buf, len);
}

static dmsfz_status t_engine_write(void *ctx, uint64_t off, const void *buf, size_t len)
{
    return dmsfz_engine_write((dmsfz_engine *)ctx, off, buf, len);
}

enum { PAT_SEQ = 0, PAT_RAND = 1 };

typedef struct workload {
    int write;
    int pattern;
    uint32_t io;          /* request size */
    uint32_t sector_off;  /* >0: random sector inside each io-sized slot (partial-block writes) */
    uint64_t nslots;      /* number of io-sized slots in the working set */
    const uint32_t *perm; /* optional permutation of slot indexes (random "first touch" order) */
} workload;

static result run_workload(const target *t, const workload *w, uint8_t *buf, uint64_t seed, uint64_t nops)
{
    result r;
    uint32_t *lat = (uint32_t *)malloc((size_t)nops * sizeof(uint32_t));
    LARGE_INTEGER f;
    LARGE_INTEGER a;
    LARGE_INTEGER b;
    LARGE_INTEGER c0;
    LARGE_INTEGER c1;
    uint64_t i;
    uint64_t rs = seed;
    double sum = 0;

    memset(&r, 0, sizeof(r));
    if (lat == NULL) {
        r.failed = 1;
        return r;
    }
    QueryPerformanceFrequency(&f);
    QueryPerformanceCounter(&c0);
    for (i = 0; i < nops; i++) {
        uint64_t slot;
        uint64_t off;
        size_t len = w->io;
        dmsfz_status st;

        if (w->perm != NULL) {
            slot = w->perm[i % w->nslots];
        } else if (w->pattern == PAT_SEQ) {
            slot = i % w->nslots;
        } else {
            slot = rng_next(&rs) % w->nslots;
        }
        off = slot * w->io;
        if (w->sector_off != 0) { /* a single 512-byte sector inside the slot */
            off += (rng_next(&rs) % (w->io / 512u)) * 512u;
            len = 512;
        }
        QueryPerformanceCounter(&a);
        st = w->write ? t->write(t->ctx, off, buf, len) : t->read(t->ctx, off, buf, len);
        QueryPerformanceCounter(&b);
        if (st != DMSFZ_STATUS_OK) {
            r.failed = 1;
            break;
        }
        lat[i] = (uint32_t)(((uint64_t)(b.QuadPart - a.QuadPart) * 1000000000ull) / (uint64_t)f.QuadPart);
        r.bytes += len;
        r.ops++;
    }
    QueryPerformanceCounter(&c1);
    r.seconds = (double)(c1.QuadPart - c0.QuadPart) / (double)f.QuadPart;
    if (r.ops > 0) {
        for (i = 0; i < r.ops; i++) {
            sum += (double)lat[i];
        }
        qsort(lat, (size_t)r.ops, sizeof(uint32_t), cmp_u32);
        r.avg_us = sum / (double)r.ops / 1000.0;
        r.p50_us = (double)lat[r.ops / 2] / 1000.0;
        r.p99_us = (double)lat[(r.ops * 99) / 100] / 1000.0;
        r.max_us = (double)lat[r.ops - 1] / 1000.0;
    }
    free(lat);
    return r;
}

static void print_header(const char *title)
{
    printf("\n%s\n", title);
    printf("  %-42s %-26s %8s %10s %10s %9s %8s %8s %9s\n", "workload", "target", "ops", "MiB/s", "IOPS",
           "avg us", "p50 us", "p99 us", "max us");
    printf("  %-42s %-26s %8s %10s %10s %9s %8s %8s %9s\n", "------------------------------------------",
           "--------------------------", "--------", "----------", "----------", "---------", "--------",
           "--------", "---------");
}

static void print_row(const char *workload, const char *tgt, const result *r)
{
    if (r->failed || r->ops == 0 || r->seconds <= 0.0) {
        printf("  %-42s %-26s   FAILED\n", workload, tgt);
        return;
    }
    printf("  %-42s %-26s %8llu %10.1f %10.0f %9.2f %8.2f %8.2f %9.1f\n", workload, tgt,
           (unsigned long long)r->ops, (double)r->bytes / (1024.0 * 1024.0) / r->seconds,
           (double)r->ops / r->seconds, r->avg_us, r->p50_us, r->p99_us, r->max_us);
    fflush(stdout);
}

/* ------------------------------------------------------------------------ */
/* Benchmark                                                                 */
/* ------------------------------------------------------------------------ */

typedef struct env {
    dmsfz_platform plat;
    char dir[MAX_PATH];
    uint64_t image_bytes;
    bfile image;        /* base image, read/write handle (direct rows only) */
    bfile image_ro;     /* base image, read-only handle (what the engine sees) */
    uint8_t *buf;       /* 64 KiB request buffer */
    uint32_t *perm4k;
    uint32_t *perm64k;
    uint64_t n4k;
    uint64_t n64k;
    int quick;
} env;

static dmsfz_engine *make_engine(env *e, int file_overlay, uint32_t block, bfile *overlay_file,
                                 const dmsfz_base_ops *base)
{
    dmsfz_engine_config cfg;
    dmsfz_overlay_backend be;
    dmsfz_engine *eng = NULL;
    dmsfz_status st;

    if (!file_overlay) {
        dmsfz_ram_overlay_config rc;
        rc.capacity_bytes = e->image_bytes;
        rc.chunk_bytes = 0;
        st = dmsfz_overlay_ram_create(&e->plat, &rc, &be);
    } else {
        dmsfz_disk_overlay_config dc;
        char path[MAX_PATH];
        memset(&dc, 0, sizeof(dc));
        snprintf(path, sizeof(path), "%s\\overlay.bin", e->dir);
        if (!bfile_open(overlay_file, path, 1, 0)) {
            return NULL;
        }
        dc.file = bfile_ops(overlay_file);
        dc.capacity_bytes = e->image_bytes;
        dc.block_size = block;
        dc.sector_size = 512;
        dc.volume_size_bytes = e->image_bytes;
        dc.session_generation = 1;
        memcpy(dc.volume_id, "DMSFZ-BENCH-VOL1", 16);
        memcpy(dc.boot_id, "BENCH-BOOT-ID-01", 16);
        st = dmsfz_overlay_disk_create(&e->plat, &dc, &be, NULL);
    }
    if (st != DMSFZ_STATUS_OK) {
        return NULL;
    }
    dmsfz_engine_config_init(&cfg);
    cfg.platform = e->plat;
    cfg.base = *base;
    cfg.backend = be;
    cfg.volume_size_bytes = e->image_bytes;
    cfg.sector_size = 512;
    cfg.block_size = block;
    st = dmsfz_engine_create(&cfg, &eng);
    if (st != DMSFZ_STATUS_OK) {
        be.destroy(be.context);
        return NULL;
    }
    return eng;
}

static void permute(uint32_t *p, uint64_t n, uint64_t seed)
{
    uint64_t i;
    uint64_t s = seed;
    for (i = 0; i < n; i++) {
        p[i] = (uint32_t)i;
    }
    for (i = n; i > 1; i--) {
        uint64_t j = rng_next(&s) % i;
        uint32_t t = p[i - 1];
        p[i - 1] = p[j];
        p[j] = t;
    }
}

static const char *pat_name(int pattern)
{
    return pattern == PAT_SEQ ? "seq" : "rand";
}

/* write(new) -> write(rewrite) -> read(overlay hit) on one fresh engine per workload shape. */
static void bench_engine_matrix(env *e, int file_overlay, uint32_t block, const char *tgt_name)
{
    static const uint32_t sizes[2] = { 4096, 65536 };
    int si;
    int pat;
    dmsfz_base_ops base;

    base.context = &e->image_ro;
    base.read = base_read_file;

    for (si = 0; si < 2; si++) {
        for (pat = 0; pat < 2; pat++) {
            bfile ovl;
            dmsfz_engine *eng;
            target t;
            workload w;
            result r;
            char name[64];
            uint64_t nslots = e->image_bytes / sizes[si];

            if (block == 65536 && sizes[si] == 4096 && pat == PAT_SEQ) {
                continue; /* keep the 64 KiB-block section short */
            }
            ovl.h = INVALID_HANDLE_VALUE;
            eng = make_engine(e, file_overlay, block, &ovl, &base);
            if (eng == NULL) {
                printf("  could not create engine for %s\n", tgt_name);
                return;
            }
            t.ctx = eng;
            t.read = t_engine_read;
            t.write = t_engine_write;

            w.write = 1;
            w.pattern = pat;
            w.io = sizes[si];
            w.sector_off = 0;
            w.nslots = nslots;
            w.perm = pat == PAT_RAND ? (sizes[si] == 4096 ? e->perm4k : e->perm64k) : NULL;

            snprintf(name, sizeof(name), "%s write %uK (%s)", pat_name(pat), sizes[si] / 1024u,
                     sizes[si] >= block ? "new blocks" : "first pass, incl. copy-up");
            r = run_workload(&t, &w, e->buf, 1, nslots);
            print_row(name, tgt_name, &r);

            snprintf(name, sizeof(name), "%s write %uK (%s)", pat_name(pat), sizes[si] / 1024u,
                     sizes[si] >= block ? "rewrite" : "second pass");
            r = run_workload(&t, &w, e->buf, 2, nslots);
            print_row(name, tgt_name, &r);

            w.write = 0;
            w.perm = NULL;
            snprintf(name, sizeof(name), "%s read %uK (overlay hit)", pat_name(pat), sizes[si] / 1024u);
            r = run_workload(&t, &w, e->buf, 3, nslots);
            print_row(name, tgt_name, &r);

            dmsfz_engine_destroy(eng);
            bfile_close(&ovl);
        }
    }
}

static void bench_engine_partial(env *e, int file_overlay, const char *tgt_name)
{
    bfile ovl;
    dmsfz_engine *eng;
    dmsfz_base_ops base;
    target t;
    workload w;
    result r;
    uint64_t nslots = e->image_bytes / 4096u;

    base.context = &e->image_ro;
    base.read = base_read_file;
    ovl.h = INVALID_HANDLE_VALUE;
    eng = make_engine(e, file_overlay, 4096, &ovl, &base);
    if (eng == NULL) {
        return;
    }
    t.ctx = eng;
    t.read = t_engine_read;
    t.write = t_engine_write;
    w.write = 1;
    w.pattern = PAT_RAND;
    w.io = 4096;
    w.sector_off = 1;
    w.nslots = nslots;
    w.perm = e->perm4k;
    r = run_workload(&t, &w, e->buf, 11, nslots);
    print_row("rand write 512B (RMW copy-up)", tgt_name, &r);
    r = run_workload(&t, &w, e->buf, 12, nslots);
    print_row("rand write 512B (in place)", tgt_name, &r);
    dmsfz_engine_destroy(eng);
    bfile_close(&ovl);
}

static void bench_passthrough(env *e)
{
    static const uint32_t sizes[2] = { 4096, 65536 };
    int si;
    int pat;
    dmsfz_base_ops base;
    dmsfz_engine *eng;
    bfile ovl;

    base.context = &e->image_ro;
    base.read = base_read_file;
    ovl.h = INVALID_HANDLE_VALUE;
    eng = make_engine(e, 0, 4096, &ovl, &base);
    if (eng == NULL) {
        return;
    }
    for (si = 0; si < 2; si++) {
        for (pat = 0; pat < 2; pat++) {
            target t;
            workload w;
            result r;
            char name[64];

            t.ctx = eng;
            t.read = t_engine_read;
            t.write = t_engine_write;
            w.write = 0;
            w.pattern = pat;
            w.io = sizes[si];
            w.sector_off = 0;
            w.nslots = e->image_bytes / sizes[si];
            w.perm = NULL;
            snprintf(name, sizeof(name), "%s read %uK (nothing redirected)", pat_name(pat), sizes[si] / 1024u);
            r = run_workload(&t, &w, e->buf, 21, w.nslots);
            print_row(name, "engine, read-through to base", &r);
        }
    }
    dmsfz_engine_destroy(eng);
}

static void bench_direct(env *e, int writes)
{
    static const uint32_t sizes[2] = { 4096, 65536 };
    int si;
    int pat;
    target t;

    t.ctx = &e->image;
    t.read = bf_read;
    t.write = bf_write;
    for (si = 0; si < 2; si++) {
        for (pat = 0; pat < 2; pat++) {
            workload w;
            result r;
            char name[64];

            w.write = writes;
            w.pattern = pat;
            w.io = sizes[si];
            w.sector_off = 0;
            w.nslots = e->image_bytes / sizes[si];
            w.perm = NULL;
            snprintf(name, sizeof(name), "%s %s %uK", pat_name(pat), writes ? "write" : "read", sizes[si] / 1024u);
            r = run_workload(&t, &w, e->buf, 31, w.nslots);
            print_row(name, writes ? "direct file write (the image)" : "direct file read (the image)", &r);
        }
    }
    if (writes) {
        workload w;
        result r;
        w.write = 1;
        w.pattern = PAT_RAND;
        w.io = 4096;
        w.sector_off = 1;
        w.nslots = e->image_bytes / 4096u;
        w.perm = e->perm4k;
        r = run_workload(&t, &w, e->buf, 32, w.nslots);
        print_row("rand write 512B", "direct file write (the image)", &r);
    }
}

/* ---- multi-threaded scaling (memory base + RAM overlay: isolates engine locking) ---------- */

typedef struct scale_arg {
    dmsfz_engine *eng;
    int write;
    uint64_t nblocks;
    uint64_t ops;
    uint64_t seed;
    uint32_t req;
    volatile LONG *go;
} scale_arg;

static unsigned __stdcall scale_thread(void *p)
{
    scale_arg *a = (scale_arg *)p;
    uint8_t *buf = (uint8_t *)malloc(a->req);
    uint64_t s = a->seed;
    uint64_t i;

    if (buf == NULL) {
        return 1;
    }
    memset(buf, 0x5A, a->req);
    while (*a->go == 0) {
        YieldProcessor();
    }
    for (i = 0; i < a->ops; i++) {
        uint64_t b = rng_next(&s) % a->nblocks;
        if (a->write) {
            (void)dmsfz_engine_write(a->eng, b * 4096u, buf, a->req);
        } else {
            (void)dmsfz_engine_read(a->eng, b * 4096u, buf, a->req);
        }
    }
    free(buf);
    return 0;
}

static void bench_scaling(env *e, uint64_t mem_bytes, uint32_t req)
{
    static const int threads[] = { 1, 2, 4, 8 };
    uint8_t *mem = (uint8_t *)malloc((size_t)mem_bytes);
    membase mb;
    dmsfz_base_ops base;
    size_t ti;
    int wr;

    if (mem == NULL) {
        return;
    }
    {
        uint64_t s = 99;
        uint64_t i;
        for (i = 0; i + 8 <= mem_bytes; i += 8) {
            uint64_t v = rng_next(&s);
            memcpy(mem + i, &v, 8);
        }
    }
    mb.data = mem;
    mb.size = mem_bytes;
    base.context = &mb;
    base.read = base_read_mem;

    printf("\nThread scaling: random %u-byte requests, %llu MiB memory base, RAM overlay, all blocks already\n"
           "redirected (isolates engine locking, atomics and copy bandwidth from file-system costs)\n",
           (unsigned)req, (unsigned long long)(mem_bytes >> 20));
    printf("  %-22s %8s %12s %12s %10s\n", "workload", "threads", "total ops/s", "per-thread", "speed-up");
    printf("  %-22s %8s %12s %12s %10s\n", "----------------------", "--------", "------------", "------------", "----------");

    for (wr = 0; wr < 2; wr++) {
        double base_rate = 0;
        for (ti = 0; ti < sizeof(threads) / sizeof(threads[0]); ti++) {
            dmsfz_engine_config cfg;
            dmsfz_overlay_backend be;
            dmsfz_ram_overlay_config rc;
            dmsfz_engine *eng = NULL;
            HANDLE h[8];
            scale_arg a[8];
            volatile LONG go = 0;
            LARGE_INTEGER f;
            LARGE_INTEGER c0;
            LARGE_INTEGER c1;
            int i;
            uint64_t ops_each = e->quick ? 100000u : 400000u;
            double secs;
            double rate;
            uint64_t b;
            uint8_t blk[4096];

            rc.capacity_bytes = mem_bytes;
            rc.chunk_bytes = 0;
            if (dmsfz_overlay_ram_create(&e->plat, &rc, &be) != DMSFZ_STATUS_OK) {
                break;
            }
            dmsfz_engine_config_init(&cfg);
            cfg.platform = e->plat;
            cfg.base = base;
            cfg.backend = be;
            cfg.volume_size_bytes = mem_bytes;
            cfg.sector_size = 512;
            cfg.block_size = 4096;
            if (dmsfz_engine_create(&cfg, &eng) != DMSFZ_STATUS_OK) {
                be.destroy(be.context);
                break;
            }
            memset(blk, 0x33, sizeof(blk));
            for (b = 0; b < mem_bytes / 4096u; b++) { /* redirect every block first */
                (void)dmsfz_engine_write(eng, b * 4096u, blk, sizeof(blk));
            }
            memset(h, 0, sizeof(h));
            for (i = 0; i < threads[ti]; i++) {
                a[i].eng = eng;
                a[i].write = wr;
                a[i].nblocks = mem_bytes / 4096u;
                a[i].ops = ops_each;
                a[i].seed = 1000u + (uint64_t)i;
                a[i].req = req;
                a[i].go = &go;
                h[i] = (HANDLE)_beginthreadex(NULL, 0, scale_thread, &a[i], 0, NULL);
            }
            QueryPerformanceFrequency(&f);
            QueryPerformanceCounter(&c0);
            InterlockedExchange(&go, 1);
            WaitForMultipleObjects((DWORD)threads[ti], h, TRUE, INFINITE);
            QueryPerformanceCounter(&c1);
            for (i = 0; i < threads[ti]; i++) {
                CloseHandle(h[i]);
            }
            secs = (double)(c1.QuadPart - c0.QuadPart) / (double)f.QuadPart;
            rate = (double)ops_each * threads[ti] / secs;
            if (ti == 0) {
                base_rate = rate;
            }
            printf("  %-22s %8d %12.0f %12.0f %9.2fx\n", wr ? "random write (rewrite)" : "random read (hit)",
                   threads[ti], rate, rate / threads[ti], rate / base_rate);
            fflush(stdout);
            dmsfz_engine_destroy(eng);
        }
    }
    free(mem);
}

/* ---- machine information -------------------------------------------------------------------- */

typedef LONG(WINAPI *rtl_get_version_fn)(OSVERSIONINFOW *);

static void print_machine_info(const env *e)
{
    int regs[4];
    char brand[49];
    SYSTEM_INFO si;
    MEMORYSTATUSEX ms;
    OSVERSIONINFOW os;
    rtl_get_version_fn rtl;
    int i;

    memset(brand, 0, sizeof(brand));
    for (i = 0; i < 3; i++) {
        __cpuid(regs, (int)(0x80000002u + (unsigned)i));
        memcpy(brand + i * 16, regs, 16);
    }
    GetNativeSystemInfo(&si);
    memset(&ms, 0, sizeof(ms));
    ms.dwLength = sizeof(ms);
    GlobalMemoryStatusEx(&ms);
    memset(&os, 0, sizeof(os));
    os.dwOSVersionInfoSize = sizeof(os);
    rtl = (rtl_get_version_fn)GetProcAddress(GetModuleHandleA("ntdll.dll"), "RtlGetVersion");
    if (rtl != NULL) {
        rtl(&os);
    }
    printf("Machine: %s\n", brand);
    printf("         %lu logical processors, %.1f GiB RAM, Windows %lu.%lu build %lu\n",
           (unsigned long)si.dwNumberOfProcessors, (double)ms.ullTotalPhys / (1024.0 * 1024.0 * 1024.0),
           (unsigned long)os.dwMajorVersion, (unsigned long)os.dwMinorVersion, (unsigned long)os.dwBuildNumber);
#if defined(_MSC_FULL_VER)
    printf("Compiler: MSVC %u (_MSC_FULL_VER), /O2 /MT, C17\n", (unsigned)_MSC_FULL_VER);
#endif
    printf("Image: %llu MiB ordinary file in %s (OS file cache warm; AV/EDR real-time scanning, if any, is active)\n",
           (unsigned long long)(e->image_bytes >> 20), e->dir);
}

static void cleanup_dir(const char *dir)
{
    char pattern[MAX_PATH + 4];
    WIN32_FIND_DATAA fd;
    HANDLE h;

    snprintf(pattern, sizeof(pattern), "%s\\*", dir);
    h = FindFirstFileA(pattern, &fd);
    if (h != INVALID_HANDLE_VALUE) {
        do {
            if (!(fd.dwFileAttributes & FILE_ATTRIBUTE_DIRECTORY)) {
                char path[MAX_PATH + 300];
                snprintf(path, sizeof(path), "%s\\%s", dir, fd.cFileName);
                DeleteFileA(path);
            }
        } while (FindNextFileA(h, &fd));
        FindClose(h);
    }
    RemoveDirectoryA(dir);
}

int main(int argc, char **argv)
{
    env e;
    LARGE_INTEGER f;
    int quick = 0;
    int scaling = 1;
    uint64_t size_mb = 256;
    const char *tmpdir = NULL;
    int i;
    uint32_t crc_before;
    uint32_t crc_after;
    uint8_t *img_buf;
    char path[MAX_PATH];

    for (i = 1; i < argc; i++) {
        if (strcmp(argv[i], "--quick") == 0) {
            quick = 1;
            size_mb = 32;
        } else if (strcmp(argv[i], "--size-mb") == 0 && i + 1 < argc) {
            size_mb = (uint64_t)_strtoui64(argv[++i], NULL, 10);
        } else if (strcmp(argv[i], "--no-scaling") == 0) {
            scaling = 0;
        } else if (strcmp(argv[i], "--tmpdir") == 0 && i + 1 < argc) {
            tmpdir = argv[++i];
        } else {
            printf("usage: %s [--quick] [--size-mb N] [--no-scaling] [--tmpdir DIR]\n", argv[0]);
            return 2;
        }
    }
    if (size_mb < 8 || size_mb > 1024 || (size_mb & 3u) != 0) {
        printf("--size-mb must be a multiple of 4 between 8 and 1024\n");
        return 2;
    }

    QueryPerformanceFrequency(&f);
    g_qpc_freq = f.QuadPart;
    memset(&e, 0, sizeof(e));
    e.plat = make_platform();
    e.quick = quick;
    e.image_bytes = size_mb << 20;
    e.image.h = INVALID_HANDLE_VALUE;
    e.image_ro.h = INVALID_HANDLE_VALUE;

    if (tmpdir != NULL) {
        snprintf(path, sizeof(path), "%s", tmpdir);
    } else {
        DWORD n = GetTempPathA(sizeof(path), path);
        if (n == 0 || n >= sizeof(path)) {
            return 2;
        }
        if (path[n - 1] == '\\') {
            path[n - 1] = '\0';
        }
    }
    snprintf(e.dir, sizeof(e.dir), "%s\\dmsfz-bench-%lu", path, (unsigned long)GetCurrentProcessId());
    if (!CreateDirectoryA(e.dir, NULL)) {
        printf("cannot create scratch directory %s\n", e.dir);
        return 2;
    }

    printf("DMS Freeze storage engine benchmark -- USER-MODE SIMULATION, NOT DRIVER PERFORMANCE\n");
    print_machine_info(&e);

    /* The base image: an ordinary scratch file with unique content. */
    snprintf(path, sizeof(path), "%s\\base.img", e.dir);
    if (!bfile_open(&e.image, path, 1, 0)) {
        printf("cannot create %s\n", path);
        cleanup_dir(e.dir);
        return 2;
    }
    img_buf = (uint8_t *)malloc(1u << 20);
    e.buf = (uint8_t *)malloc(65536);
    e.n4k = e.image_bytes / 4096u;
    e.n64k = e.image_bytes / 65536u;
    e.perm4k = (uint32_t *)malloc((size_t)e.n4k * sizeof(uint32_t));
    e.perm64k = (uint32_t *)malloc((size_t)e.n64k * sizeof(uint32_t));
    if (img_buf == NULL || e.buf == NULL || e.perm4k == NULL || e.perm64k == NULL) {
        printf("out of memory\n");
        return 2;
    }
    {
        uint64_t off;
        uint64_t s = 0xB3C4;
        for (off = 0; off < e.image_bytes; off += (1u << 20)) {
            size_t j;
            for (j = 0; j + 8 <= (1u << 20); j += 8) {
                uint64_t v = rng_next(&s);
                memcpy(img_buf + j, &v, 8);
            }
            if (bf_write(&e.image, off, img_buf, 1u << 20) != DMSFZ_STATUS_OK) {
                printf("cannot fill the image\n");
                return 2;
            }
        }
    }
    memset(e.buf, 0xA7, 65536);
    permute(e.perm4k, e.n4k, 0x1234);
    permute(e.perm64k, e.n64k, 0x5678);
    if (!bfile_open(&e.image_ro, e.image.path, 0, 1)) {
        printf("cannot reopen the image read-only\n");
        return 2;
    }

    /* Integrity reference for the baseline image, and a warm OS cache. */
    {
        uint64_t off;
        crc_before = 0;
        for (off = 0; off < e.image_bytes; off += (1u << 20)) {
            (void)bf_read(&e.image_ro, off, img_buf, 1u << 20);
            crc_before = dmsfz_crc32c_extend(crc_before, img_buf, 1u << 20);
        }
    }

    printf("Each row is one pass over the %llu MiB image (4K rows: %llu requests, 64K rows: %llu requests).\n",
           (unsigned long long)size_mb, (unsigned long long)e.n4k, (unsigned long long)e.n64k);
    printf("Latency is measured per request around the call; throughput over the whole pass.\n");

    print_header("A. Reads (base = the image through a READ-ONLY handle)");
    bench_direct(&e, 0);
    bench_passthrough(&e);
    print_header("B. Engine, RAM overlay, 4 KiB blocks: write new blocks -> rewrite -> read overlay hits");
    bench_engine_matrix(&e, 0, 4096, "engine + RAM overlay");
    bench_engine_partial(&e, 0, "engine + RAM overlay");
    print_header("C. Engine, file overlay (ordinary file slot store), 4 KiB blocks");
    bench_engine_matrix(&e, 1, 4096, "engine + file overlay");
    bench_engine_partial(&e, 1, "engine + file overlay");
    print_header("D. Engine, RAM overlay, 64 KiB blocks (note the cost of sub-block writes)");
    bench_engine_matrix(&e, 0, 65536, "engine + RAM ovl, 64K blocks");

    /* The baseline must be byte-identical after every engine run above. */
    {
        uint64_t off;
        crc_after = 0;
        for (off = 0; off < e.image_bytes; off += (1u << 20)) {
            (void)bf_read(&e.image_ro, off, img_buf, 1u << 20);
            crc_after = dmsfz_crc32c_extend(crc_after, img_buf, 1u << 20);
        }
        printf("\nBaseline image CRC32C before engine runs: 0x%08X, after: 0x%08X -> %s\n", crc_before, crc_after,
               crc_before == crc_after ? "UNCHANGED (as required)" : "CHANGED -- THIS IS A BUG");
        if (crc_before != crc_after) {
            cleanup_dir(e.dir);
            return 1;
        }
    }

    /* Direct writes modify the benchmark's own scratch image, so they run last. */
    print_header("E. Direct writes to the image (for comparison; modifies the scratch image, run last)");
    bench_direct(&e, 1);

    if (scaling) {
        bench_scaling(&e, 64ull << 20, 4096); /* big working set: copy bandwidth matters */
        bench_scaling(&e, 4ull << 20, 512);   /* small requests, cache resident: per-request engine cost */
    }

    printf("\nNotes: user-mode simulation. Rows compare ReadFile/WriteFile through the OS file cache with the\n"
           "engine running on the same primitives; memory-only rows isolate engine CPU cost. Do not read these\n"
           "numbers as driver performance: the driver runs in a storage stack with IRP/paging overheads, on a\n"
           "physical device, with kernel locks and per-request completion paths.\n");

    free(img_buf);
    free(e.buf);
    free(e.perm4k);
    free(e.perm64k);
    bfile_close(&e.image_ro);
    bfile_close(&e.image);
    cleanup_dir(e.dir);
    return 0;
}
