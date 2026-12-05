/*
 * DMS Freeze volume filter: the layout blob (freeze/docs/PHASE6_DESIGN.md section 3) and the request splitting built on it.
 *
 * This header and DmsFreezeFltLayout.c are portable C (no kernel headers): they are compiled into the driver and into the host test
 * driver\tests\test_layout.c, which checks every validation rule and the splitting of requests at extent boundaries.
 */
#ifndef DMS_FREEZE_FLT_LAYOUT_H
#define DMS_FREEZE_FLT_LAYOUT_H

#include <stddef.h>
#include <stdint.h>

#define DMSFZ_LAYOUT_MAGIC 0x4C5A4644u /* "DFZL" little endian */
#define DMSFZ_LAYOUT_VERSION 1u
#define DMSFZ_LAYOUT_HEADER_SIZE 32u
#define DMSFZ_LAYOUT_EXTENT_SIZE 24u
#define DMSFZ_LAYOUT_MAX_EXTENTS 1024u
#define DMSFZ_LAYOUT_MAX_BLOB (DMSFZ_LAYOUT_HEADER_SIZE + DMSFZ_LAYOUT_EXTENT_SIZE * DMSFZ_LAYOUT_MAX_EXTENTS + 4u)
#define DMSFZ_LAYOUT_MIN_CONTROL_BYTES 8192u

#define DMSFZ_LAYOUT_OVERLAY_RAM 1u
#define DMSFZ_LAYOUT_OVERLAY_DISK 2u

#define DMSFZ_LAYOUT_FLAG_SYSTEM_VOLUME 0x1u
#define DMSFZ_LAYOUT_FLAG_ENCRYPT 0x2u
#define DMSFZ_LAYOUT_FLAGS_KNOWN 0x3u

#define DMSFZ_EXTENT_CONTROL 1u
#define DMSFZ_EXTENT_OVERLAY 2u
#define DMSFZ_EXTENT_STATE_SPACE 3u
#define DMSFZ_EXTENT_PERSISTENT_SPACE 4u

typedef enum _DMSFZ_LAYOUT_RESULT {
    DMSFZ_LAYOUT_OK = 0,
    DMSFZ_LAYOUT_BAD_SIZE,          /* shorter than a header and a CRC, longer than the maximum, or not header + 24 N + 4 */
    DMSFZ_LAYOUT_BAD_MAGIC,
    DMSFZ_LAYOUT_BAD_VERSION,
    DMSFZ_LAYOUT_BAD_HEADER_SIZE,
    DMSFZ_LAYOUT_BAD_COUNT,         /* 0 or more than 1024 extents */
    DMSFZ_LAYOUT_BAD_CRC,
    DMSFZ_LAYOUT_BAD_OVERLAY_TYPE,
    DMSFZ_LAYOUT_BAD_OVERLAY_SIZE,  /* 0 MiB */
    DMSFZ_LAYOUT_BAD_FLAGS,         /* unknown flag bits */
    DMSFZ_LAYOUT_BAD_SECTOR_SIZE,   /* not 512 or 4096, or different from the volume's */
    DMSFZ_LAYOUT_BAD_EXTENT,        /* misaligned, empty, unknown kind or non-zero reserved */
    DMSFZ_LAYOUT_OUT_OF_VOLUME,     /* an extent ends beyond the volume, or overflows */
    DMSFZ_LAYOUT_OVERLAP,
    DMSFZ_LAYOUT_NO_CONTROL,        /* not exactly one control extent */
    DMSFZ_LAYOUT_CONTROL_TOO_SMALL, /* control extent below 8 KiB */
    DMSFZ_LAYOUT_NO_OVERLAY_EXTENT  /* overlay type disk without an overlay extent */
} DMSFZ_LAYOUT_RESULT;

typedef struct _DMSFZ_LAYOUT_EXTENT {
    uint64_t Offset;                /* volume byte offset */
    uint64_t Length;
    uint32_t Kind;                  /* DMSFZ_EXTENT_* */
} DMSFZ_LAYOUT_EXTENT;

/* A maximal run of touching extents of any kind, sorted by Start: every byte inside is pass-through. */
typedef struct _DMSFZ_LAYOUT_RANGE {
    uint64_t Start;
    uint64_t End;                   /* exclusive */
} DMSFZ_LAYOUT_RANGE;

typedef struct _DMSFZ_LAYOUT {
    uint32_t OverlayType;
    uint32_t OverlayMb;
    uint32_t Flags;
    uint32_t SectorSize;
    uint32_t ExtentCount;
    uint32_t ControlIndex;          /* index in Extents */
    uint32_t OverlayExtentCount;
    uint32_t RangeCount;
    uint64_t PassThroughBytes;      /* sum of every extent's length */
    uint64_t OverlayBytes;          /* sum of the overlay extents */
    DMSFZ_LAYOUT_EXTENT Extents[DMSFZ_LAYOUT_MAX_EXTENTS]; /* in blob order: overlay extents in this order form the overlay medium */
    DMSFZ_LAYOUT_RANGE Ranges[DMSFZ_LAYOUT_MAX_EXTENTS];   /* sorted, coalesced */
} DMSFZ_LAYOUT, *PDMSFZ_LAYOUT;

/*
 * Validates `blob` completely (PHASE6_DESIGN.md section 3) against a volume of `volumeBytes` bytes with `sectorSize`-byte sectors and
 * fills `layout`, which is also the work area: its contents are meaningless unless DMSFZ_LAYOUT_OK is returned.
 */
DMSFZ_LAYOUT_RESULT DmsfzLayoutParse(const uint8_t *blob, size_t length, uint64_t volumeBytes, uint32_t sectorSize,
    DMSFZ_LAYOUT *layout);

const char *DmsfzLayoutResultName(DMSFZ_LAYOUT_RESULT result);

typedef enum _DMSFZ_RANGE_CLASS {
    DMSFZ_RANGE_NONE_PASS = 0,      /* no byte of the request is in an extent */
    DMSFZ_RANGE_ALL_PASS = 1,       /* every byte is in extents */
    DMSFZ_RANGE_MIXED = 2
} DMSFZ_RANGE_CLASS;

DMSFZ_RANGE_CLASS DmsfzLayoutClassify(const DMSFZ_LAYOUT *layout, uint64_t offset, uint64_t length);

/*
 * The next segment of [offset, offset + remaining): the longest prefix that is entirely inside the extents (*passThrough = 1) or
 * entirely outside them (*passThrough = 0). remaining must be > 0.
 */
uint64_t DmsfzLayoutNextSegment(const DMSFZ_LAYOUT *layout, uint64_t offset, uint64_t remaining, int *passThrough);

#endif /* DMS_FREEZE_FLT_LAYOUT_H */
