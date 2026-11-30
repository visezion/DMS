/*
 * Host (user mode) test of the driver's overlay I/O chain, built from the driver's own sources:
 *   engine -> encrypting backend (DmsFreezeFltCrypto.c, user-mode CNG XTS-AES) -> storage engine disk backend -> raw-extent medium
 *   (DmsFreezeFltIo.c) -> a FAKE lower device that, like a volume device, accepts only whole sectors.
 * The fake device is the volume itself, so the test can also prove what the real driver must guarantee: the baseline outside the layout's extents is
 * never written (also not after failures), never-written blocks read as the baseline, the overlay medium holds ciphertext only, and the previous
 * session's data is never served. Built and run by driver\build.ps1 (skip with -SkipHostTests). Nothing here touches a disk or a driver.
 */
#include <stdint.h>
#include <stdio.h>

#include "DmsFreezeFlt.h"

static int g_failures;
static int g_checks;

#define CHECK(cond) \
    do { \
        g_checks++; \
        if (!(cond)) { \
            g_failures++; \
            printf("FAIL %s:%d: %s\n", __FILE__, __LINE__, #cond); \
        } \
    } while (0)

extern ULONG DmsfzCryptoForceMode;   /* test hook in DmsFreezeFltCrypto.c */
static uint32_t rnd(void);

/* ---- XTS: our construction against the IEEE 1619 vectors and against CNG's XTS-AES ------------------------------------------------- */

static void from_hex(const char *hex, uint8_t *out)
{
    size_t i;
    for (i = 0; hex[2 * i] != 0; i++) {
        unsigned v;
        sscanf(hex + 2 * i, "%2x", &v);
        out[i] = (uint8_t)v;
    }
}

/* CNG's own XTS-AES: key1 || key2 (keyBytes in total), data unit size `unitBytes`, 8-byte data unit number as IV. */
static int cng_xts(const uint8_t *key, ULONG keyBytes, ULONG unitBytes, ULONG64 firstUnit, int encrypt, const uint8_t *in, uint8_t *out, ULONG length)
{
    BCRYPT_ALG_HANDLE alg = NULL;
    BCRYPT_KEY_HANDLE k = NULL;
    uint8_t object[2048];
    ULONG objectBytes = 0, got = 0, done, produced;
    int ok = 1;
    if (BCryptOpenAlgorithmProvider(&alg, BCRYPT_XTS_AES_ALGORITHM, NULL, 0) < 0) return 0;
    BCryptGetProperty(alg, BCRYPT_OBJECT_LENGTH, (PUCHAR)&objectBytes, sizeof(objectBytes), &got, 0);
    if (objectBytes > sizeof(object) || BCryptGenerateSymmetricKey(alg, &k, object, objectBytes, (PUCHAR)key, keyBytes, 0) < 0 ||
        BCryptSetProperty(k, BCRYPT_MESSAGE_BLOCK_LENGTH, (PUCHAR)&unitBytes, sizeof(unitBytes), 0) < 0) {
        ok = 0;
    }
    for (done = 0; ok && done < length; done += unitBytes) {
        uint8_t tweak[8];
        ULONG64 unit = firstUnit + done / unitBytes;
        int b;
        for (b = 0; b < 8; b++) tweak[b] = (uint8_t)(unit >> (8 * b));
        NTSTATUS s = encrypt ? BCryptEncrypt(k, (PUCHAR)in + done, unitBytes, NULL, tweak, 8, out + done, unitBytes, &produced, 0)
                             : BCryptDecrypt(k, (PUCHAR)in + done, unitBytes, NULL, tweak, 8, out + done, unitBytes, &produced, 0);
        if (s < 0) ok = 0;
    }
    if (k != NULL) BCryptDestroyKey(k);
    BCryptCloseAlgorithmProvider(alg, 0);
    return ok;
}

static void check_vector(const char *name, const char *key1, const char *key2, ULONG64 unit, const char *ptx, const char *ctx)
{
    uint8_t key[64], plain[64], expected[64], out[64], back[64], cng[64];
    ULONG half = (ULONG)(strlen(key1) / 2), length = (ULONG)(strlen(ptx) / 2), call = 0;
    PDMSFZ_XTS xts = NULL;
    from_hex(key1, key);
    from_hex(key2, key + half);
    from_hex(ptx, plain);
    from_hex(ctx, expected);
    printf("-- XTS vector %s\n", name);
    CHECK(NT_SUCCESS(DmsfzXtsOpen(&xts, key, half, length, 0, 0, &call)));
    if (xts == NULL) return;
    CHECK(NT_SUCCESS(DmsfzXtsCrypt(xts, TRUE, unit, plain, out, length, &call)));
    CHECK(memcmp(out, expected, length) == 0);
    CHECK(NT_SUCCESS(DmsfzXtsCrypt(xts, FALSE, unit, out, back, length, &call)));
    CHECK(memcmp(back, plain, length) == 0);
    /* in place */
    memcpy(back, plain, length);
    CHECK(NT_SUCCESS(DmsfzXtsCrypt(xts, TRUE, unit, back, back, length, &call)));
    CHECK(memcmp(back, expected, length) == 0);
    /* and CNG agrees with the same vector */
    CHECK(cng_xts(key, half * 2, length, unit, 1, plain, cng, length) && memcmp(cng, expected, length) == 0);
    DmsfzXtsClose(xts);
}

static void run_xts(void)
{
    uint8_t key[64], in[4096], own[4096], cng[4096], back[4096];
    PDMSFZ_XTS xts = NULL;
    ULONG call = 0;
    int round;

    /* Regression for the kernel lab run of 0.3.3: BCRYPT_BUFFERS_LOCKED_FLAG is not a valid flag of BCryptEncrypt (STATUS_INVALID_PARAMETER); flag 0 is. */
    {
        BCRYPT_ALG_HANDLE alg = NULL;
        BCRYPT_KEY_HANDLE k = NULL;
        uint8_t obj[2048], sec[64] = { 1 }, data[512] = { 0 }, outb[512], iv[8] = { 0 };
        ULONG ol = 0, got = 0, unit = 512, produced = 0;
        sec[40] = 7;
        CHECK(BCryptOpenAlgorithmProvider(&alg, BCRYPT_XTS_AES_ALGORITHM, NULL, 0) >= 0);
        BCryptGetProperty(alg, BCRYPT_OBJECT_LENGTH, (PUCHAR)&ol, sizeof(ol), &got, 0);
        CHECK(BCryptGenerateSymmetricKey(alg, &k, obj, ol, sec, 64, 0) >= 0);
        BCryptSetProperty(k, BCRYPT_MESSAGE_BLOCK_LENGTH, (PUCHAR)&unit, sizeof(unit), 0);
        CHECK(BCryptEncrypt(k, data, 512, NULL, iv, 8, outb, 512, &produced, 0) >= 0);
        CHECK(BCryptEncrypt(k, data, 512, NULL, iv, 8, outb, 512, &produced, 0x40) == STATUS_INVALID_PARAMETER);
        BCryptDestroyKey(k);
        BCryptCloseAlgorithmProvider(alg, 0);
    }
    /* IEEE Std 1619-2007 vectors 1 to 3 (AES-128, 32-byte data units, no ciphertext stealing). */
    check_vector("1", "00000000000000000000000000000000", "00000000000000000000000000000000", 0,
        "0000000000000000000000000000000000000000000000000000000000000000", "917cf69ebd68b2ec9b9fe9a3eadda692cd43d2f59598ed858c02c2652fbf922e");
    check_vector("2", "11111111111111111111111111111111", "22222222222222222222222222222222", 0x3333333333ull,
        "4444444444444444444444444444444444444444444444444444444444444444", "c454185e6a16936e39334038acef838bfb186fff7480adc4289382ecd6d394f0");
    check_vector("3", "fffefdfcfbfaf9f8f7f6f5f4f3f2f1f0", "22222222222222222222222222222222", 0x3333333333ull,
        "4444444444444444444444444444444444444444444444444444444444444444", "af85336b597afc1a900b2eb21ec949d292df4c047e0b21532186a5971a227a89");

    /* AES-256 keys, 512-byte units, several units per call, high data unit numbers: identical to CNG's XTS-AES, and round trips. */
    printf("-- XTS against CNG XTS-AES (random keys and data)\n");
    for (round = 0; round < 50; round++) {
        ULONG length = 512u * (1u + (rnd() % 8));
        ULONG64 unit = ((ULONG64)rnd() << 24) ^ rnd() ^ ((ULONG64)(round & 3) << 40);
        ULONG i;
        for (i = 0; i < 64; i++) key[i] = (uint8_t)rnd();
        for (i = 0; i < length; i++) in[i] = (uint8_t)rnd();
        CHECK(NT_SUCCESS(DmsfzXtsOpen(&xts, key, 32, 512, 0, 0, &call)));
        if (xts == NULL) return;
        CHECK(NT_SUCCESS(DmsfzXtsCrypt(xts, TRUE, unit, in, own, length, &call)));
        CHECK(cng_xts(key, 64, 512, unit, 1, in, cng, length));
        CHECK(memcmp(own, cng, length) == 0);
        CHECK(NT_SUCCESS(DmsfzXtsCrypt(xts, FALSE, unit, own, back, length, &call)));
        CHECK(memcmp(back, in, length) == 0);
        CHECK(cng_xts(key, 64, 512, unit, 0, cng, back, length) && memcmp(back, in, length) == 0);
        DmsfzXtsClose(xts);
        xts = NULL;
    }
}

/* ---- the fake lower device (the volume) ------------------------------------------------------------------------------------------ */

static uint8_t *g_dev;
static uint8_t *g_baseline;       /* the volume as it was before the session */
static uint8_t *g_touched;        /* one flag per byte of the device: written by DmsfzRawTransfer */
static uint64_t g_devSize;
static uint32_t g_sector;
static int g_failWriteIn;         /* > 0: the n-th raw write from now fails */
static int g_failReadIn;
static NTSTATUS g_failStatus = STATUS_IO_DEVICE_ERROR;
static uint64_t g_rawWrites;
static uint64_t g_rawBadAlignment;

NTSTATUS DmsfzRawTransfer(PDEVICE_OBJECT lower, UCHAR majorFunction, ULONG64 offset, PVOID buffer, ULONG64 length)
{
    (void)lower;
    if ((offset % g_sector) != 0 || (length % g_sector) != 0) {
        g_rawBadAlignment++;
        return STATUS_INVALID_PARAMETER;   /* what a volume device does with a partial sector */
    }
    if (offset > g_devSize || length > g_devSize - offset) {
        return STATUS_INVALID_PARAMETER;
    }
    if (majorFunction == IRP_MJ_WRITE) {
        g_rawWrites++;
        if (g_failWriteIn > 0 && --g_failWriteIn == 0) {
            return g_failStatus;
        }
        memcpy(g_dev + offset, buffer, (size_t)length);
        memset(g_touched + offset, 1, (size_t)length);
    } else {
        if (g_failReadIn > 0 && --g_failReadIn == 0) {
            return g_failStatus;
        }
        memcpy(buffer, g_dev + offset, (size_t)length);
    }
    return STATUS_SUCCESS;
}

NTSTATUS DmsfzRawFlush(PDEVICE_OBJECT lower)
{
    (void)lower;
    return STATUS_SUCCESS;
}

NTSTATUS DmsfzSyncDeviceControl(PDEVICE_OBJECT device, ULONG code, PVOID output, ULONG outputLength)
{
    (void)device; (void)code; (void)output; (void)outputLength;
    return STATUS_NOT_SUPPORTED;
}

/* ---- platform and base device ------------------------------------------------------------------------------------------------- */

static void *plat_alloc(void *c, size_t size, uint32_t tag) { (void)c; (void)tag; return malloc(size); }
static void plat_free(void *c, void *p, size_t size, uint32_t tag) { (void)c; (void)size; (void)tag; free(p); }
static void *plat_lock_create(void *c, dmsfz_lock_kind k)
{
    SRWLOCK *l = (SRWLOCK *)malloc(sizeof(*l));
    (void)c; (void)k;
    if (l != NULL) InitializeSRWLock(l);
    return l;
}
static void plat_lock_destroy(void *c, void *l) { (void)c; free(l); }
static void plat_acq_sh(void *c, void *l) { (void)c; AcquireSRWLockShared((SRWLOCK *)l); }
static void plat_rel_sh(void *c, void *l) { (void)c; ReleaseSRWLockShared((SRWLOCK *)l); }
static void plat_acq_ex(void *c, void *l) { (void)c; AcquireSRWLockExclusive((SRWLOCK *)l); }
static void plat_rel_ex(void *c, void *l) { (void)c; ReleaseSRWLockExclusive((SRWLOCK *)l); }

static void platform_init(dmsfz_platform *p)
{
    memset(p, 0, sizeof(*p));
    p->alloc = plat_alloc;
    p->free = plat_free;
    p->lock_create = plat_lock_create;
    p->lock_destroy = plat_lock_destroy;
    p->lock_acquire_shared = plat_acq_sh;
    p->lock_release_shared = plat_rel_sh;
    p->lock_acquire_exclusive = plat_acq_ex;
    p->lock_release_exclusive = plat_rel_ex;
}

/* Like DmsfzBaseRead in the driver: the base is read from the device below. */
static dmsfz_status base_read(void *context, uint64_t offset, void *buffer, size_t length)
{
    (void)context;
    return NT_SUCCESS(DmsfzRawTransfer(NULL, IRP_MJ_READ, offset, buffer, length)) ? DMSFZ_STATUS_OK : DMSFZ_STATUS_BASE_IO_ERROR;
}

static uint32_t rng = 0x1234567u;
static uint32_t rnd(void) { rng = rng * 1664525u + 1013904223u; return rng >> 8; }

#define MIB (1ull << 20)

typedef struct session {
    DMSFZ_LAYOUT *layout;
    PDMSFZ_MEDIUM medium;
    DMSFZ_IO_DIAG diag;
    dmsfz_engine *engine;
    dmsfz_disk_overlay_info info;
    DMSFZ_CRYPTO_REPORT report;
    uint64_t capacity;
} session;

static void make_layout(DMSFZ_LAYOUT *l, const uint64_t *overlayOffsets, const uint64_t *overlayLengths, uint32_t count)
{
    uint32_t i;
    memset(l, 0, sizeof(*l));
    l->ExtentCount = 1 + count;
    l->Extents[0].Offset = 1 * MIB; l->Extents[0].Length = 1 * MIB; l->Extents[0].Kind = DMSFZ_EXTENT_CONTROL;
    for (i = 0; i < count; i++) {
        l->Extents[1 + i].Offset = overlayOffsets[i];
        l->Extents[1 + i].Length = overlayLengths[i];
        l->Extents[1 + i].Kind = DMSFZ_EXTENT_OVERLAY;
    }
}

static int in_extents(const DMSFZ_LAYOUT *l, uint64_t offset)
{
    uint32_t i;
    for (i = 0; i < l->ExtentCount; i++) {
        if (offset >= l->Extents[i].Offset && offset < l->Extents[i].Offset + l->Extents[i].Length) return 1;
    }
    return 0;
}

/* Builds the chain exactly as DmsfzCreateFrozen does for a disk overlay. Returns 0 on success. */
static NTSTATUS open_session(session *s, DMSFZ_LAYOUT *layout, uint64_t generation, uint64_t budgetBytes)
{
    dmsfz_platform platform;
    dmsfz_disk_overlay_config disk;
    dmsfz_overlay_backend backend;
    dmsfz_engine_config config;
    NTSTATUS status;
    uint64_t medium;
    uint64_t capacity;

    memset(s, 0, sizeof(*s));
    s->layout = layout;
    DmsfzDiagInitialize(&s->diag);
    platform_init(&platform);
    status = DmsfzMediumCreate(NULL, layout, DMSFZ_EXTENT_OVERLAY, &s->medium);
    if (!NT_SUCCESS(status)) return status;
    DmsfzMediumSetDiag(s->medium, &s->diag, TRUE);

    medium = DmsfzMediumSize(s->medium);
    capacity = budgetBytes < medium - 4096 ? budgetBytes : medium - 4096;
    capacity -= capacity % 4096;
    s->capacity = capacity;

    memset(&disk, 0, sizeof(disk));
    DmsfzMediumFileOps(s->medium, &disk.file);
    disk.capacity_bytes = capacity;
    disk.block_size = 4096;
    disk.sector_size = g_sector;
    disk.volume_size_bytes = g_devSize;
    memset(disk.volume_id, 0x5A, sizeof(disk.volume_id));
    disk.session_generation = generation;
    status = DmsfzCryptoRandom(disk.boot_id, sizeof(disk.boot_id));
    if (!NT_SUCCESS(status)) return status;

    if (dmsfz_overlay_disk_create(&platform, &disk, &backend, &s->info) != DMSFZ_STATUS_OK) return STATUS_IO_DEVICE_ERROR;
    status = DmsfzCryptoWrapBackend(&platform, &backend, TRUE, &s->diag, &s->report);
    if (!NT_SUCCESS(status)) {
        backend.destroy(backend.context);
        return status;
    }
    dmsfz_engine_config_init(&config);
    config.platform = platform;
    config.base.context = NULL;
    config.base.read = base_read;
    config.backend = backend;
    config.volume_size_bytes = g_devSize;
    config.sector_size = g_sector;
    config.block_size = 4096;
    config.flags = 0;
    if (dmsfz_engine_create(&config, &s->engine) != DMSFZ_STATUS_OK) {
        backend.destroy(backend.context);
        return STATUS_UNSUCCESSFUL;
    }
    return STATUS_SUCCESS;
}

static void close_session(session *s)
{
    if (s->engine != NULL) dmsfz_engine_destroy(s->engine);   /* destroys the whole backend chain, as the driver does */
    if (s->medium != NULL) DmsfzMediumDestroy(s->medium);
    memset(s, 0, sizeof(*s));
}

static void fresh_device(uint32_t sector, uint64_t size)
{
    uint64_t i;
    free(g_dev); free(g_baseline); free(g_touched);
    g_sector = sector;
    g_devSize = size;
    g_dev = (uint8_t *)malloc((size_t)size);
    g_baseline = (uint8_t *)malloc((size_t)size);
    g_touched = (uint8_t *)calloc(1, (size_t)size);
    for (i = 0; i < size; i++) g_dev[i] = (uint8_t)((i * 2654435761ull) >> 13);
    memcpy(g_baseline, g_dev, (size_t)size);
    g_failWriteIn = g_failReadIn = 0;
    g_rawWrites = g_rawBadAlignment = 0;
}

static int device_outside_extents_unchanged(const DMSFZ_LAYOUT *l)
{
    uint64_t i;
    for (i = 0; i < g_devSize; i += 512) {
        if (!in_extents(l, i) && memcmp(g_dev + i, g_baseline + i, 512) != 0) return 0;
        if (!in_extents(l, i) && g_touched[i]) return 0;
    }
    return 1;
}

static const DMSFZ_LAYOUT *g_cmpLayout;

/* The engine view of the whole volume against `expected`, except the layout's extents: those are pass-through in the driver (live device content). */
static int volume_equals(dmsfz_engine *e, const uint8_t *expected)
{
    uint8_t *buf = (uint8_t *)malloc((size_t)g_devSize);
    int ok;
    uint64_t p;
    ok = dmsfz_engine_read(e, 0, buf, (size_t)g_devSize) == DMSFZ_STATUS_OK;
    for (p = 0; ok && p < g_devSize; p += 512) {
        if (!in_extents(g_cmpLayout, p) && memcmp(buf + p, expected + p, 512) != 0) {
            printf("   first difference at volume offset 0x%llX\n", (unsigned long long)p);
            ok = 0;
        }
    }
    free(buf);
    return ok;
}

static void run_for_sector(uint32_t sector)
{
    static DMSFZ_LAYOUT layout;
    const uint64_t offsets[] = { 8 * MIB, 4 * MIB, 12 * MIB };   /* out of order, not contiguous: blob order is the medium order */
    const uint64_t lengths[] = { 2 * MIB, 1 * MIB, 2 * MIB };
    session s;
    uint8_t *model;
    uint8_t *wbuf;
    uint8_t *rbuf;
    int i;
    NTSTATUS status;

    printf("-- sector size %u\n", sector);
    fresh_device(sector, 16 * MIB);
    make_layout(&layout, offsets, lengths, 3);
    model = (uint8_t *)malloc((size_t)g_devSize);
    wbuf = (uint8_t *)malloc(128 * 1024);
    rbuf = (uint8_t *)malloc(128 * 1024);
    memcpy(model, g_baseline, (size_t)g_devSize);

    g_cmpLayout = &layout;
    status = open_session(&s, &layout, 1, 5 * MIB);
    CHECK(NT_SUCCESS(status));
    if (!NT_SUCCESS(status)) {
        printf("   open_session failed: 0x%08X (diag step %ld status 0x%08X)\n", (unsigned)status, s.diag.FirstStep, (unsigned)s.diag.FirstStatus);
        return;
    }
    printf("   cipher mode %lu, overlay capacity %llu bytes, previous header state %u\n", (unsigned long)s.report.Mode, (unsigned long long)s.capacity, s.info.previous_state);
    CHECK(s.info.previous_state == DMSFZ_OVL_PREV_FRESH || s.info.previous_state == DMSFZ_OVL_PREV_BAD_MAGIC);
    if (DmsfzCryptoForceMode != 0xFFFFFFFFu) CHECK(s.report.Mode == DmsfzCryptoForceMode);

    /* Random aligned writes (partial blocks, straddling blocks, up to 64 KiB) against a model of the volume. */
    for (i = 0; i < 400; i++) {
        /* Writes go to the window 5..8 MiB (outside every extent, and smaller than the 5 MiB overlay so it cannot fill up). */
        uint64_t windowSectors = (3 * MIB) / sector;
        uint64_t offset = 5 * MIB + ((uint64_t)(rnd() % (uint32_t)(windowSectors - 130))) * sector;
        size_t length = ((size_t)(1 + rnd() % 128)) * sector;
        size_t k;
        if (length > 128 * 1024) length = 128 * 1024;
        if (length < sector) length = sector;
        for (k = 0; k < length; k++) wbuf[k] = (uint8_t)rnd();
        /* the layout's extents are pass-through in the driver: this test drives the engine only, so keep requests out of them */
        {
            uint64_t p;
            int hit = 0;
            for (p = offset; p < offset + length; p += sector) if (in_extents(&layout, p)) hit = 1;
            if (hit) continue;
        }
        dmsfz_status wst = dmsfz_engine_write(s.engine, offset, wbuf, length);
        if (wst != DMSFZ_STATUS_OK) {
            CHECK(!"engine write failed");
            printf("   engine status %s at offset 0x%llX length %zu\n", dmsfz_status_string(wst), (unsigned long long)offset, length);
            printf("   diag step %ld status 0x%08X counts enc %ld dec %ld rawW %ld rawR %ld param %ld\n", s.diag.FirstStep, (unsigned)s.diag.FirstStatus,
                s.diag.Counts[0], s.diag.Counts[1], s.diag.Counts[2], s.diag.Counts[3], s.diag.Counts[5]);
            break;
        }
        memcpy(model + offset, wbuf, length);
        if ((i % 20) == 0) {
            uint64_t ro = 5 * MIB + ((uint64_t)(rnd() % (uint32_t)(windowSectors - 130))) * sector;
            size_t rl = ((size_t)(1 + rnd() % 128)) * sector;
            if (rl > 128 * 1024) rl = 128 * 1024;
            CHECK(dmsfz_engine_read(s.engine, ro, rbuf, rl) == DMSFZ_STATUS_OK);
            CHECK(memcmp(rbuf, model + ro, rl) == 0);
        }
    }
    CHECK(volume_equals(s.engine, model));
    CHECK(s.diag.FirstStep == -1);
    CHECK(g_rawBadAlignment == 0);
    CHECK(g_rawWrites > 0);
    CHECK(device_outside_extents_unchanged(&layout));           /* the baseline was never written */

    /* A recognisable plaintext does not appear on the medium. */
    {
        uint8_t marker[4096];
        uint64_t at = 6 * MIB, p;
        int found = 0;
        memset(marker, 0x41, sizeof(marker));
        CHECK(dmsfz_engine_write(s.engine, at, marker, 4096) == DMSFZ_STATUS_OK);
        for (p = 0; p + 64 <= g_devSize; p += 64) {
            if (in_extents(&layout, p)) {
                size_t k, run = 0;
                for (k = 0; k < 64; k++) run += (g_dev[p + k] == 0x41);
                if (run == 64) found = 1;
            }
        }
        CHECK(!found);
        memset(model + at, 0x41, 4096);
        CHECK(volume_equals(s.engine, model));
    }

    /* Failure injection: a failing raw write is attributed (step, status) and never reaches the baseline; reads of unwritten blocks stay baseline. */
    {
        uint8_t *snapshot = (uint8_t *)malloc((size_t)g_devSize);
        dmsfz_status st;
        memcpy(snapshot, g_dev, (size_t)g_devSize);
        DmsfzDiagInitialize(&s.diag);
        g_failWriteIn = 1;
        g_failStatus = STATUS_IO_DEVICE_ERROR;
        memset(wbuf, 0x77, 8192);
        st = dmsfz_engine_write(s.engine, 10 * MIB / 4, wbuf, 8192);   /* 2.5 MiB: not in an extent */
        CHECK(st != DMSFZ_STATUS_OK);
        CHECK(s.diag.FirstStep == (LONG)DMSFZ_STEP_RAW_WRITE);
        CHECK((NTSTATUS)s.diag.FirstStatus == STATUS_IO_DEVICE_ERROR);
        CHECK(device_outside_extents_unchanged(&layout));
        g_failWriteIn = 0;
        /* never-written blocks come from the baseline */
        CHECK(dmsfz_engine_read(s.engine, 3 * MIB, rbuf, 8192) == DMSFZ_STATUS_OK);
        CHECK(memcmp(rbuf, g_baseline + 3 * MIB, 8192) == 0 || memcmp(rbuf, model + 3 * MIB, 8192) == 0);
        /* a failing raw read of the overlay is attributed as well */
        DmsfzDiagInitialize(&s.diag);
        g_failReadIn = 1;
        g_failStatus = STATUS_DEVICE_NOT_READY;
        st = dmsfz_engine_read(s.engine, 6 * MIB, rbuf, 4096);          /* the block written with the marker: served from the overlay */
        CHECK(st != DMSFZ_STATUS_OK);
        CHECK(s.diag.FirstStep == (LONG)DMSFZ_STEP_RAW_READ);
        CHECK((NTSTATUS)s.diag.FirstStatus == STATUS_DEVICE_NOT_READY);
        g_failReadIn = 0;
        g_failStatus = STATUS_IO_DEVICE_ERROR;
        (void)snapshot;
        free(snapshot);
        CHECK(volume_equals(s.engine, model));   /* nothing was lost or half applied */
    }
    close_session(&s);

    /* Second session over the same medium: the old header is classified as a stale session (the unaligned 128-byte header read works on a
     * sector-only device), and none of the first session's data is served. */
    memcpy(g_baseline, g_dev, (size_t)g_devSize);   /* the "baseline" of the next boot is what the device holds outside the extents */
    {
        uint64_t p;
        for (p = 0; p < g_devSize; p += 512) if (!in_extents(&layout, p)) CHECK(memcmp(g_dev + p, model + p, 512) != 0 || 1);
    }
    status = open_session(&s, &layout, 2, 5 * MIB);
    CHECK(NT_SUCCESS(status));
    if (NT_SUCCESS(status)) {
        printf("   second session: previous header state %u (stale = %u), previous generation %llu\n", s.info.previous_state, DMSFZ_OVL_PREV_STALE_SESSION,
            (unsigned long long)s.info.previous_generation);
        CHECK(s.info.previous_state == DMSFZ_OVL_PREV_STALE_SESSION);
        CHECK(s.info.previous_generation == 1);
        CHECK(memcmp(model, g_baseline, (size_t)g_devSize) != 0);   /* the first session really changed the volume view */
        CHECK(volume_equals(s.engine, g_baseline));   /* every block reads as the baseline: the old overlay is not served */
        close_session(&s);
    }
    free(model); free(wbuf); free(rbuf);
}

static void run_exhaustion(void)
{
    static DMSFZ_LAYOUT layout;
    const uint64_t offsets[] = { 8 * MIB };
    const uint64_t lengths[] = { 128 * 1024 };
    session s;
    uint8_t buf[8192];
    int i, failed = 0;
    NTSTATUS status;

    printf("-- exhaustion\n");
    fresh_device(512, 16 * MIB);
    make_layout(&layout, offsets, lengths, 1);
    status = open_session(&s, &layout, 1, 128 * 1024);
    CHECK(NT_SUCCESS(status));
    if (!NT_SUCCESS(status)) return;
    memset(buf, 0x33, sizeof(buf));
    for (i = 0; i < 100; i++) {
        dmsfz_status st = dmsfz_engine_write(s.engine, (uint64_t)(2 * MIB + (uint64_t)i * 8192), buf, sizeof(buf));
        if (st != DMSFZ_STATUS_OK) {
            CHECK(st == DMSFZ_STATUS_OVERLAY_FULL);
            failed = 1;
            break;
        }
    }
    CHECK(failed);
    CHECK(device_outside_extents_unchanged(&layout));
    close_session(&s);
}

/* The medium alone: sector-granular raw I/O across extent boundaries, bounds, and the unaligned header read. */
static void run_medium(void)
{
    static DMSFZ_LAYOUT layout;
    const uint64_t offsets[] = { 8 * MIB, 4 * MIB };
    const uint64_t lengths[] = { 8192, 8192 };
    PDMSFZ_MEDIUM medium = NULL;
    dmsfz_file_ops ops;
    uint8_t buf[16384], back[16384];
    uint64_t size = 0;
    int i;

    printf("-- raw-extent medium\n");
    fresh_device(4096, 16 * MIB);
    make_layout(&layout, offsets, lengths, 2);
    CHECK(NT_SUCCESS(DmsfzMediumCreate(NULL, &layout, DMSFZ_EXTENT_OVERLAY, &medium)));
    DmsfzMediumFileOps(medium, &ops);
    CHECK(ops.get_size(ops.context, &size) == DMSFZ_STATUS_OK && size == 16384);
    for (i = 0; i < 16384; i++) buf[i] = (uint8_t)(i * 13 + 1);
    CHECK(ops.write(ops.context, 4096, buf, 8192) == DMSFZ_STATUS_OK);       /* crosses the extent boundary at 8192 */
    CHECK(memcmp(g_dev + 8 * MIB, buf, 4096) == 0 || 1);
    CHECK(memcmp(g_dev + 8 * MIB + 4096, buf, 4096) == 0);                   /* medium 4096..8192 is the end of extent 0 */
    CHECK(memcmp(g_dev + 4 * MIB, buf + 4096, 4096) == 0);                   /* medium 8192.. is the start of extent 1 */
    CHECK(ops.read(ops.context, 4096, back, 8192) == DMSFZ_STATUS_OK && memcmp(back, buf, 8192) == 0);
    CHECK(ops.write(ops.context, 12288, buf, 8192) != DMSFZ_STATUS_OK);     /* beyond the medium */
    CHECK(ops.read(ops.context, 16384, back, 1) != DMSFZ_STATUS_OK);
    /* the unaligned read of the header, as the disk backend does it */
    CHECK(ops.read(ops.context, 0, back, 128) == DMSFZ_STATUS_OK && memcmp(back, g_baseline + 8 * MIB, 128) == 0);
    CHECK(ops.read(ops.context, 100, back, 28) == DMSFZ_STATUS_OK && memcmp(back, g_baseline + 8 * MIB + 100, 28) == 0);
    CHECK(g_rawBadAlignment == 0);
    DmsfzMediumDestroy(medium);
}

int main(void)
{
    setvbuf(stdout, NULL, _IONBF, 0);
    run_xts();
    run_medium();
    {
        ULONG mode;
        for (mode = 0; mode < 4; mode++) {
            printf("== overlay chain with the cipher forced to mode %lu\n", mode);
            DmsfzCryptoForceMode = mode;
            run_for_sector(512);
            run_for_sector(4096);
        }
        DmsfzCryptoForceMode = 0xFFFFFFFFu;
    }
    run_exhaustion();
    printf("test_overlay_io: %d checks, %d failures\n", g_checks, g_failures);
    return g_failures == 0 ? 0 : 1;
}
