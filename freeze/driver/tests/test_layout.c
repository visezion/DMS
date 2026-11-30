/*
 * Host (user mode) test of the layout parser and the request splitting of the DMS Freeze volume filter. Nothing here touches a disk,
 * a volume or a driver. Built and run by driver\build.ps1 (skip with -SkipHostTests).
 */
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "DmsFreezeFltLayout.h"
#include "dmsfz_crc32c.h"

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

#define CHECK_RESULT(expected, actual) \
    do { \
        DMSFZ_LAYOUT_RESULT r_ = (actual); \
        g_checks++; \
        if (r_ != (expected)) { \
            g_failures++; \
            printf("FAIL %s:%d: expected '%s', got '%s'\n", __FILE__, __LINE__, DmsfzLayoutResultName(expected), \
                DmsfzLayoutResultName(r_)); \
        } \
    } while (0)

typedef struct { uint64_t offset, length; uint32_t kind, reserved; } ext_t;

static void put32(uint8_t *p, uint32_t v) { p[0] = (uint8_t)v; p[1] = (uint8_t)(v >> 8); p[2] = (uint8_t)(v >> 16); p[3] = (uint8_t)(v >> 24); }
static void put64(uint8_t *p, uint64_t v) { put32(p, (uint32_t)v); put32(p + 4, (uint32_t)(v >> 32)); }

typedef struct {
    uint32_t magic, version, header_size, count_override; /* count_override 0xFFFFFFFF = real count */
    uint32_t overlay_type, overlay_mb, flags, sector;
    int bad_crc;
    int trailing; /* extra bytes after the CRC */
} spec_t;

static spec_t good_spec(void)
{
    spec_t s;
    s.magic = DMSFZ_LAYOUT_MAGIC; s.version = 1; s.header_size = 32; s.count_override = 0xFFFFFFFFu;
    s.overlay_type = DMSFZ_LAYOUT_OVERLAY_DISK; s.overlay_mb = 64; s.flags = 3; s.sector = 512;
    s.bad_crc = 0; s.trailing = 0;
    return s;
}

static size_t build(uint8_t *out, const spec_t *s, const ext_t *e, uint32_t n)
{
    size_t len = 32 + (size_t)n * 24;
    uint32_t i;
    memset(out, 0, 32 + 1100 * 24 + 16);
    put32(out, s->magic); put32(out + 4, s->version); put32(out + 8, s->header_size);
    put32(out + 12, s->count_override == 0xFFFFFFFFu ? n : s->count_override);
    put32(out + 16, s->overlay_type); put32(out + 20, s->overlay_mb); put32(out + 24, s->flags); put32(out + 28, s->sector);
    for (i = 0; i < n; i++) {
        put64(out + 32 + i * 24, e[i].offset); put64(out + 40 + i * 24, e[i].length);
        put32(out + 48 + i * 24, e[i].kind); put32(out + 52 + i * 24, e[i].reserved);
    }
    put32(out + len, dmsfz_crc32c(out, len) ^ (s->bad_crc ? 1u : 0u));
    return len + 4 + (size_t)s->trailing;
}

#define VOLUME (1ull << 30)
#define MIB (1ull << 20)

static DMSFZ_LAYOUT *g_layout;
static uint8_t g_blob[32 + 1100 * 24 + 16];

static DMSFZ_LAYOUT_RESULT parse(const spec_t *s, const ext_t *e, uint32_t n, uint64_t volume, uint32_t sector)
{
    size_t len = build(g_blob, s, e, n);
    return DmsfzLayoutParse(g_blob, len, volume, sector, g_layout);
}

static const ext_t kGood[] = {
    { 1 * MIB, 1 * MIB, DMSFZ_EXTENT_CONTROL, 0 },
    { 40 * MIB, 32 * MIB, DMSFZ_EXTENT_OVERLAY, 0 },   /* the first overlay extent is the one with the HIGHER offset */
    { 3 * MIB, 32 * MIB, DMSFZ_EXTENT_OVERLAY, 0 },
    { 100 * MIB, 256 * MIB, DMSFZ_EXTENT_STATE_SPACE, 0 },
    { 400 * MIB, 64 * MIB, DMSFZ_EXTENT_PERSISTENT_SPACE, 0 },
};

static void test_valid(void)
{
    spec_t s = good_spec();
    CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, kGood, 5, VOLUME, 512));
    CHECK(g_layout->ExtentCount == 5);
    CHECK(g_layout->OverlayType == DMSFZ_LAYOUT_OVERLAY_DISK);
    CHECK(g_layout->OverlayMb == 64);
    CHECK(g_layout->Flags == 3);
    CHECK(g_layout->ControlIndex == 0);
    CHECK(g_layout->OverlayExtentCount == 2);
    CHECK(g_layout->OverlayBytes == 64 * MIB);
    CHECK(g_layout->PassThroughBytes == (1 + 32 + 32 + 256 + 64) * MIB);
    /* Blob order is kept: it defines the overlay medium. */
    CHECK(g_layout->Extents[1].Offset == 40 * MIB && g_layout->Extents[2].Offset == 3 * MIB);
    CHECK(g_layout->RangeCount == 5 && g_layout->Ranges[0].Start == 1 * MIB && g_layout->Ranges[1].Start == 3 * MIB);
}

static void test_valid_ranges(void)
{
    spec_t s = good_spec();
    ext_t e[] = {
        { 4 * MIB, 1 * MIB, DMSFZ_EXTENT_CONTROL, 0 },
        { 10 * MIB, 8 * MIB, DMSFZ_EXTENT_OVERLAY, 0 },
        { 5 * MIB, 5 * MIB, DMSFZ_EXTENT_OVERLAY, 0 },   /* touches both neighbours: 4M..18M is one range */
        { 100 * MIB, 1 * MIB, DMSFZ_EXTENT_STATE_SPACE, 0 },
    };
    CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, e, 4, VOLUME, 512));
    CHECK(g_layout->RangeCount == 2);
    CHECK(g_layout->Ranges[0].Start == 4 * MIB && g_layout->Ranges[0].End == 18 * MIB);
    CHECK(g_layout->Ranges[1].Start == 100 * MIB && g_layout->Ranges[1].End == 101 * MIB);
    CHECK(g_layout->OverlayExtentCount == 2 && g_layout->Extents[1].Offset == 10 * MIB && g_layout->Extents[2].Offset == 5 * MIB);
    /* RAM overlay needs no overlay extent; control only. */
    s.overlay_type = DMSFZ_LAYOUT_OVERLAY_RAM;
    CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, e, 1, VOLUME, 512));
    CHECK(g_layout->RangeCount == 1);
    /* The very end of the volume is inside it; 4096-byte sectors work. */
    {
        ext_t last[] = { { VOLUME - 8192, 8192, DMSFZ_EXTENT_CONTROL, 0 } };
        s.sector = 4096;
        CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, last, 1, VOLUME, 4096));
        s.sector = 512;
        CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, last, 1, VOLUME, 512));
    }
}

static void test_header_errors(void)
{
    spec_t s;
    ext_t e[] = { { 1 * MIB, 1 * MIB, DMSFZ_EXTENT_CONTROL, 0 }, { 4 * MIB, 8 * MIB, DMSFZ_EXTENT_OVERLAY, 0 } };

    s = good_spec(); s.magic ^= 1;          CHECK_RESULT(DMSFZ_LAYOUT_BAD_MAGIC, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.version = 2;         CHECK_RESULT(DMSFZ_LAYOUT_BAD_VERSION, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.version = 0;         CHECK_RESULT(DMSFZ_LAYOUT_BAD_VERSION, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.header_size = 36;    CHECK_RESULT(DMSFZ_LAYOUT_BAD_HEADER_SIZE, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.count_override = 0;  CHECK_RESULT(DMSFZ_LAYOUT_BAD_COUNT, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.count_override = 1025; CHECK_RESULT(DMSFZ_LAYOUT_BAD_COUNT, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.count_override = 3;  CHECK_RESULT(DMSFZ_LAYOUT_BAD_SIZE, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.count_override = 1;  CHECK_RESULT(DMSFZ_LAYOUT_BAD_SIZE, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.trailing = 1;        CHECK_RESULT(DMSFZ_LAYOUT_BAD_SIZE, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.bad_crc = 1;         CHECK_RESULT(DMSFZ_LAYOUT_BAD_CRC, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.overlay_type = 0;    CHECK_RESULT(DMSFZ_LAYOUT_BAD_OVERLAY_TYPE, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.overlay_type = 3;    CHECK_RESULT(DMSFZ_LAYOUT_BAD_OVERLAY_TYPE, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.overlay_mb = 0;      CHECK_RESULT(DMSFZ_LAYOUT_BAD_OVERLAY_SIZE, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.flags = 4;           CHECK_RESULT(DMSFZ_LAYOUT_BAD_FLAGS, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.flags = 0x80000000u; CHECK_RESULT(DMSFZ_LAYOUT_BAD_FLAGS, parse(&s, e, 2, VOLUME, 512));
    s = good_spec(); s.sector = 1024;       CHECK_RESULT(DMSFZ_LAYOUT_BAD_SECTOR_SIZE, parse(&s, e, 2, VOLUME, 1024));
    s = good_spec(); s.sector = 4096;       CHECK_RESULT(DMSFZ_LAYOUT_BAD_SECTOR_SIZE, parse(&s, e, 2, VOLUME, 512)); /* differs from the volume's */
    s = good_spec(); s.sector = 512;        CHECK_RESULT(DMSFZ_LAYOUT_BAD_SECTOR_SIZE, parse(&s, e, 2, VOLUME, 4096));
    s = good_spec();
    CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, e, 2, VOLUME, 512));

    /* Sizes: too short, too long, empty, NULL. */
    {
        size_t len = build(g_blob, &s, e, 2);
        CHECK_RESULT(DMSFZ_LAYOUT_BAD_SIZE, DmsfzLayoutParse(g_blob, 35, VOLUME, 512, g_layout));
        CHECK_RESULT(DMSFZ_LAYOUT_BAD_SIZE, DmsfzLayoutParse(g_blob, 0, VOLUME, 512, g_layout));
        CHECK_RESULT(DMSFZ_LAYOUT_BAD_SIZE, DmsfzLayoutParse(NULL, len, VOLUME, 512, g_layout));
        CHECK_RESULT(DMSFZ_LAYOUT_BAD_SIZE, DmsfzLayoutParse(g_blob, len - 1, VOLUME, 512, g_layout));
        CHECK_RESULT(DMSFZ_LAYOUT_BAD_SIZE, DmsfzLayoutParse(g_blob, DMSFZ_LAYOUT_MAX_BLOB + 1, VOLUME, 512, g_layout));
    }
}

static void test_extent_errors(void)
{
    spec_t s = good_spec();
    ext_t base[] = { { 1 * MIB, 1 * MIB, DMSFZ_EXTENT_CONTROL, 0 }, { 4 * MIB, 8 * MIB, DMSFZ_EXTENT_OVERLAY, 0 } };
    ext_t e[3];

    memcpy(e, base, sizeof(base));
    e[1].offset += 1;                  CHECK_RESULT(DMSFZ_LAYOUT_BAD_EXTENT, parse(&s, e, 2, VOLUME, 512));
    memcpy(e, base, sizeof(base));
    e[1].length += 100;                CHECK_RESULT(DMSFZ_LAYOUT_BAD_EXTENT, parse(&s, e, 2, VOLUME, 512));
    memcpy(e, base, sizeof(base));
    e[1].length = 0;                   CHECK_RESULT(DMSFZ_LAYOUT_BAD_EXTENT, parse(&s, e, 2, VOLUME, 512));
    memcpy(e, base, sizeof(base));
    e[1].kind = 0;                     CHECK_RESULT(DMSFZ_LAYOUT_BAD_EXTENT, parse(&s, e, 2, VOLUME, 512));
    memcpy(e, base, sizeof(base));
    e[1].kind = 5;                     CHECK_RESULT(DMSFZ_LAYOUT_BAD_EXTENT, parse(&s, e, 2, VOLUME, 512));
    memcpy(e, base, sizeof(base));
    e[1].reserved = 1;                 CHECK_RESULT(DMSFZ_LAYOUT_BAD_EXTENT, parse(&s, e, 2, VOLUME, 512));
    memcpy(e, base, sizeof(base));
    e[1].offset = VOLUME - 4096;       CHECK_RESULT(DMSFZ_LAYOUT_OUT_OF_VOLUME, parse(&s, e, 2, VOLUME, 512)); /* ends 4096 + 8M beyond */
    memcpy(e, base, sizeof(base));
    e[1].offset = VOLUME;              CHECK_RESULT(DMSFZ_LAYOUT_OUT_OF_VOLUME, parse(&s, e, 2, VOLUME, 512));
    memcpy(e, base, sizeof(base));
    e[1].offset = 0xFFFFFFFFFFFFFE00ull; e[1].length = 1024; CHECK_RESULT(DMSFZ_LAYOUT_OUT_OF_VOLUME, parse(&s, e, 2, VOLUME, 512)); /* wraps */
    memcpy(e, base, sizeof(base));
    e[1].offset = 1 * MIB;             CHECK_RESULT(DMSFZ_LAYOUT_OVERLAP, parse(&s, e, 2, VOLUME, 512));       /* identical start */
    memcpy(e, base, sizeof(base));
    e[1].offset = 1 * MIB + 512;       CHECK_RESULT(DMSFZ_LAYOUT_OVERLAP, parse(&s, e, 2, VOLUME, 512));       /* inside the control */
    memcpy(e, base, sizeof(base));
    e[1].offset = 1 * MIB - 4096; e[1].length = 8192; CHECK_RESULT(DMSFZ_LAYOUT_OVERLAP, parse(&s, e, 2, VOLUME, 512)); /* straddles its start */
    memcpy(e, base, sizeof(base));
    e[1].offset = 1 * MIB - 8192; e[1].length = 8192; CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, e, 2, VOLUME, 512));       /* touches only */

    /* The control extent. */
    memcpy(e, base, sizeof(base));
    e[0].kind = DMSFZ_EXTENT_STATE_SPACE; CHECK_RESULT(DMSFZ_LAYOUT_NO_CONTROL, parse(&s, e, 2, VOLUME, 512));
    memcpy(e, base, sizeof(base));
    e[1].kind = DMSFZ_EXTENT_CONTROL;     CHECK_RESULT(DMSFZ_LAYOUT_NO_CONTROL, parse(&s, e, 2, VOLUME, 512));  /* two */
    memcpy(e, base, sizeof(base));
    e[0].length = 4096;                   CHECK_RESULT(DMSFZ_LAYOUT_CONTROL_TOO_SMALL, parse(&s, e, 2, VOLUME, 512));
    memcpy(e, base, sizeof(base));
    e[0].length = 8192;                   CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, e, 2, VOLUME, 512));
    memcpy(e, base, sizeof(base));
    e[0].length = 8192 - 512;             CHECK_RESULT(DMSFZ_LAYOUT_CONTROL_TOO_SMALL, parse(&s, e, 2, VOLUME, 512));

    /* A disk overlay needs an overlay extent. */
    memcpy(e, base, sizeof(base));
    e[1].kind = DMSFZ_EXTENT_STATE_SPACE; CHECK_RESULT(DMSFZ_LAYOUT_NO_OVERLAY_EXTENT, parse(&s, e, 2, VOLUME, 512));

    /* Limits: 1024 extents are fine, 1025 are not. */
    {
        static ext_t many[1100];
        uint32_t i;
        many[0].offset = 1 * MIB; many[0].length = 1 * MIB; many[0].kind = DMSFZ_EXTENT_CONTROL; many[0].reserved = 0;
        for (i = 1; i < 1100; i++) {
            many[i].offset = (4 + 2 * (uint64_t)i) * MIB; many[i].length = 1 * MIB; many[i].kind = DMSFZ_EXTENT_OVERLAY; many[i].reserved = 0;
        }
        CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, many, 1024, 4ull << 40, 512));
        CHECK(g_layout->ExtentCount == 1024 && g_layout->RangeCount == 1024);
        CHECK_RESULT(DMSFZ_LAYOUT_BAD_SIZE, parse(&s, many, 1025, 4ull << 40, 512)); /* longer than the largest legal blob: the size cap answers first */
        /* Reverse order input is sorted for the ranges, kept for the extents. */
        for (i = 1; i < 1024; i++) {
            many[i].offset = (4 + 2 * (uint64_t)(1024 - i)) * MIB;
        }
        CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, many, 1024, 4ull << 40, 512));
        CHECK(g_layout->Ranges[1].Start < g_layout->Ranges[2].Start && g_layout->Ranges[1022].Start < g_layout->Ranges[1023].Start);
        CHECK(g_layout->Extents[1].Offset > g_layout->Extents[2].Offset);
    }
}

/* ---- request splitting ------------------------------------------------------------------------------------------------------- */

static uint32_t rng_state = 12345;
static uint32_t rnd(void) { rng_state = rng_state * 1664525u + 1013904223u; return rng_state >> 8; }

static void test_splitting(void)
{
    /* 256 sectors of 512 bytes; extents at random sector runs; compare against a per-sector map. */
    enum { SECTORS = 256 };
    int round;

    for (round = 0; round < 400; round++) {
        spec_t s = good_spec();
        ext_t e[8];
        uint8_t map[SECTORS];
        uint32_t n = 1;
        uint32_t i;
        uint32_t tries;
        uint32_t request;

        memset(map, 0, sizeof(map));
        s.overlay_type = DMSFZ_LAYOUT_OVERLAY_RAM;
        /* A control extent of 16 sectors (8 KiB) plus up to 6 more random, non overlapping, extents. */
        {
            uint32_t at = rnd() % (SECTORS - 16);
            e[0].offset = (uint64_t)at * 512; e[0].length = 16 * 512; e[0].kind = DMSFZ_EXTENT_CONTROL; e[0].reserved = 0;
            memset(map + at, 1, 16);
        }
        for (tries = 0; tries < 20 && n < 7; tries++) {
            uint32_t at = rnd() % SECTORS;
            uint32_t len = 1 + rnd() % 12;
            int clash = 0;
            if (at + len > SECTORS) continue;
            for (i = at; i < at + len; i++) clash |= map[i];
            if (clash) continue;
            memset(map + at, 1, len);
            e[n].offset = (uint64_t)at * 512; e[n].length = (uint64_t)len * 512; e[n].kind = DMSFZ_EXTENT_STATE_SPACE; e[n].reserved = 0;
            n++;
        }
        CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, e, n, (uint64_t)SECTORS * 512, 512));

        for (request = 0; request < 200; request++) {
            uint32_t first = rnd() % SECTORS;
            uint32_t count = 1 + rnd() % (SECTORS - first);
            uint64_t offset = (uint64_t)first * 512;
            uint64_t length = (uint64_t)count * 512;
            uint64_t done = 0;
            int anyPass = 0, anyNormal = 0;
            DMSFZ_RANGE_CLASS expected;

            for (i = first; i < first + count; i++) { if (map[i]) anyPass = 1; else anyNormal = 1; }
            expected = (anyPass && anyNormal) ? DMSFZ_RANGE_MIXED : (anyPass ? DMSFZ_RANGE_ALL_PASS : DMSFZ_RANGE_NONE_PASS);
            CHECK(DmsfzLayoutClassify(g_layout, offset, length) == expected);

            /* The segments tile the request exactly, each one is uniform and has the right kind, and neighbours differ in kind. */
            {
                int previous = -1;
                int guard = 0;
                while (done < length && guard++ < 1000) {
                    int pass = -1;
                    uint64_t seg = DmsfzLayoutNextSegment(g_layout, offset + done, length - done, &pass);
                    uint64_t k;
                    CHECK(seg > 0 && seg <= length - done);
                    CHECK(seg % 512 == 0);
                    for (k = 0; k < seg; k += 512) {
                        CHECK(map[(offset + done + k) / 512] == (uint8_t)pass);
                    }
                    CHECK(pass != previous); /* maximal segments */
                    previous = pass;
                    done += seg;
                }
                CHECK(done == length);
            }
        }
        /* Zero length and requests beyond the last extent. */
        CHECK(DmsfzLayoutClassify(g_layout, 0, 0) == DMSFZ_RANGE_NONE_PASS);
        {
            int pass = -1;
            uint64_t seg = DmsfzLayoutNextSegment(g_layout, (uint64_t)SECTORS * 512 + 4096, 4096, &pass);
            CHECK(seg == 4096 && pass == 0);
        }
    }

    /* The motivating cases, spelled out: a request that straddles an extent boundary is split in two or three. */
    {
        spec_t s = good_spec();
        ext_t e[] = { { 64 * 512, 16 * 512, DMSFZ_EXTENT_CONTROL, 0 }, { 200 * 512, 8 * 512, DMSFZ_EXTENT_OVERLAY, 0 } };
        int pass = -1;
        uint64_t seg;
        CHECK_RESULT(DMSFZ_LAYOUT_OK, parse(&s, e, 2, 4096 * 512, 512));
        /* ends inside the control extent */
        seg = DmsfzLayoutNextSegment(g_layout, 60 * 512, 8 * 512, &pass);
        CHECK(seg == 4 * 512 && pass == 0);
        seg = DmsfzLayoutNextSegment(g_layout, 64 * 512, 4 * 512, &pass);
        CHECK(seg == 4 * 512 && pass == 1);
        /* starts inside, runs out */
        seg = DmsfzLayoutNextSegment(g_layout, 78 * 512, 8 * 512, &pass);
        CHECK(seg == 2 * 512 && pass == 1);
        seg = DmsfzLayoutNextSegment(g_layout, 80 * 512, 6 * 512, &pass);
        CHECK(seg == 6 * 512 && pass == 0);
        /* covers an extent completely: three segments */
        seg = DmsfzLayoutNextSegment(g_layout, 190 * 512, 30 * 512, &pass);
        CHECK(seg == 10 * 512 && pass == 0);
        seg = DmsfzLayoutNextSegment(g_layout, 200 * 512, 20 * 512, &pass);
        CHECK(seg == 8 * 512 && pass == 1);
        seg = DmsfzLayoutNextSegment(g_layout, 208 * 512, 12 * 512, &pass);
        CHECK(seg == 12 * 512 && pass == 0);
    }
}

int main(void)
{
    g_layout = (DMSFZ_LAYOUT *)calloc(1, sizeof(*g_layout));
    if (g_layout == NULL) {
        printf("out of memory\n");
        return 2;
    }
    {
        spec_t s = good_spec();
        ext_t e[5];
        memcpy(e, kGood, sizeof(e));
        e[1].offset = 10 * MIB; /* 10M..42M overlaps 3M..35M */
        CHECK_RESULT(DMSFZ_LAYOUT_OVERLAP, parse(&s, e, 5, VOLUME, 512));
    }
    test_valid();
    test_valid_ranges();
    test_header_errors();
    test_extent_errors();
    test_splitting();
    printf("test_layout: %d checks, %d failures\n", g_checks, g_failures);
    free(g_layout);
    return g_failures == 0 ? 0 : 1;
}
