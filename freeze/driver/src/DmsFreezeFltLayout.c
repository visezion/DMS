/*
 * DMS Freeze volume filter: layout validation and request splitting. Portable C, see DmsFreezeFltLayout.h.
 * Everything here is non-paged code (no pageable section is used by this driver) and allocates nothing.
 */
#include <string.h>

#include "DmsFreezeFltLayout.h"
#include "dmsfz_crc32c.h"

static uint32_t LayoutGet32(const uint8_t *p)
{
    return (uint32_t)p[0] | ((uint32_t)p[1] << 8) | ((uint32_t)p[2] << 16) | ((uint32_t)p[3] << 24);
}

static uint64_t LayoutGet64(const uint8_t *p)
{
    return (uint64_t)LayoutGet32(p) | ((uint64_t)LayoutGet32(p + 4) << 32);
}

const char *DmsfzLayoutResultName(DMSFZ_LAYOUT_RESULT result)
{
    switch (result) {
    case DMSFZ_LAYOUT_OK: return "ok";
    case DMSFZ_LAYOUT_BAD_SIZE: return "bad size";
    case DMSFZ_LAYOUT_BAD_MAGIC: return "bad magic";
    case DMSFZ_LAYOUT_BAD_VERSION: return "bad version";
    case DMSFZ_LAYOUT_BAD_HEADER_SIZE: return "bad header size";
    case DMSFZ_LAYOUT_BAD_COUNT: return "bad extent count";
    case DMSFZ_LAYOUT_BAD_CRC: return "bad crc";
    case DMSFZ_LAYOUT_BAD_OVERLAY_TYPE: return "bad overlay type";
    case DMSFZ_LAYOUT_BAD_OVERLAY_SIZE: return "bad overlay size";
    case DMSFZ_LAYOUT_BAD_FLAGS: return "bad flags";
    case DMSFZ_LAYOUT_BAD_SECTOR_SIZE: return "bad sector size";
    case DMSFZ_LAYOUT_BAD_EXTENT: return "bad extent";
    case DMSFZ_LAYOUT_OUT_OF_VOLUME: return "extent outside the volume";
    case DMSFZ_LAYOUT_OVERLAP: return "extents overlap";
    case DMSFZ_LAYOUT_NO_CONTROL: return "not exactly one control extent";
    case DMSFZ_LAYOUT_CONTROL_TOO_SMALL: return "control extent below 8 KiB";
    case DMSFZ_LAYOUT_NO_OVERLAY_EXTENT: return "disk overlay without an overlay extent";
    default: return "unknown";
    }
}

DMSFZ_LAYOUT_RESULT DmsfzLayoutParse(const uint8_t *blob, size_t length, uint64_t volumeBytes, uint32_t sectorSize,
    DMSFZ_LAYOUT *layout)
{
    uint32_t count;
    uint32_t i;
    uint32_t controlCount = 0;
    uint32_t overlayCount = 0;
    uint64_t passBytes = 0;
    uint64_t overlayBytes = 0;
    uint32_t controlIndex = 0;
    uint32_t overlayType;
    uint32_t overlayMb;
    uint32_t flags;
    uint32_t blobSector;
    /* The caller's layout doubles as the work area (a kernel stack cannot hold 40 KiB of arrays). */
    DMSFZ_LAYOUT_EXTENT *extents;
    DMSFZ_LAYOUT_RANGE *sorted;

    if (blob == NULL || layout == NULL || length < DMSFZ_LAYOUT_HEADER_SIZE + 4u || length > DMSFZ_LAYOUT_MAX_BLOB) {
        return DMSFZ_LAYOUT_BAD_SIZE;
    }
    extents = layout->Extents;
    sorted = layout->Ranges;
    if (LayoutGet32(blob) != DMSFZ_LAYOUT_MAGIC) {
        return DMSFZ_LAYOUT_BAD_MAGIC;
    }
    if (LayoutGet32(blob + 4) != DMSFZ_LAYOUT_VERSION) {
        return DMSFZ_LAYOUT_BAD_VERSION;
    }
    if (LayoutGet32(blob + 8) != DMSFZ_LAYOUT_HEADER_SIZE) {
        return DMSFZ_LAYOUT_BAD_HEADER_SIZE;
    }
    count = LayoutGet32(blob + 12);
    if (count == 0 || count > DMSFZ_LAYOUT_MAX_EXTENTS) {
        return DMSFZ_LAYOUT_BAD_COUNT;
    }
    if (length != (size_t)DMSFZ_LAYOUT_HEADER_SIZE + (size_t)count * DMSFZ_LAYOUT_EXTENT_SIZE + 4u) {
        return DMSFZ_LAYOUT_BAD_SIZE;
    }
    if (LayoutGet32(blob + length - 4) != dmsfz_crc32c(blob, length - 4u)) {
        return DMSFZ_LAYOUT_BAD_CRC;
    }

    overlayType = LayoutGet32(blob + 16);
    overlayMb = LayoutGet32(blob + 20);
    flags = LayoutGet32(blob + 24);
    blobSector = LayoutGet32(blob + 28);
    if (overlayType != DMSFZ_LAYOUT_OVERLAY_RAM && overlayType != DMSFZ_LAYOUT_OVERLAY_DISK) {
        return DMSFZ_LAYOUT_BAD_OVERLAY_TYPE;
    }
    if (overlayMb == 0) {
        return DMSFZ_LAYOUT_BAD_OVERLAY_SIZE;
    }
    if ((flags & ~DMSFZ_LAYOUT_FLAGS_KNOWN) != 0) {
        return DMSFZ_LAYOUT_BAD_FLAGS;
    }
    if ((blobSector != 512u && blobSector != 4096u) || blobSector != sectorSize) {
        return DMSFZ_LAYOUT_BAD_SECTOR_SIZE;
    }

    for (i = 0; i < count; i++) {
        const uint8_t *p = blob + DMSFZ_LAYOUT_HEADER_SIZE + (size_t)i * DMSFZ_LAYOUT_EXTENT_SIZE;
        uint64_t offset = LayoutGet64(p);
        uint64_t extLength = LayoutGet64(p + 8);
        uint32_t kind = LayoutGet32(p + 16);
        uint32_t reserved = LayoutGet32(p + 20);
        uint64_t end;

        if (extLength == 0 || (offset % blobSector) != 0 || (extLength % blobSector) != 0 || reserved != 0 ||
            kind < DMSFZ_EXTENT_CONTROL || kind > DMSFZ_EXTENT_PERSISTENT_SPACE) {
            return DMSFZ_LAYOUT_BAD_EXTENT;
        }
        end = offset + extLength;
        if (end < offset || end > volumeBytes) {
            return DMSFZ_LAYOUT_OUT_OF_VOLUME;
        }
        extents[i].Offset = offset;
        extents[i].Length = extLength;
        extents[i].Kind = kind;
        sorted[i].Start = offset;
        sorted[i].End = end;
        passBytes += extLength; /* cannot overflow: the extents are inside the volume and are checked below not to overlap */
        if (kind == DMSFZ_EXTENT_CONTROL) {
            controlCount++;
            controlIndex = i;
        } else if (kind == DMSFZ_EXTENT_OVERLAY) {
            overlayCount++;
            overlayBytes += extLength;
        }
    }

    /* Sort by start (insertion sort: at most 1024 entries, once per volume start), then reject overlaps and coalesce touching runs. */
    for (i = 1; i < count; i++) {
        DMSFZ_LAYOUT_RANGE key = sorted[i];
        uint32_t j = i;
        while (j > 0 && sorted[j - 1].Start > key.Start) {
            sorted[j] = sorted[j - 1];
            j--;
        }
        sorted[j] = key;
    }
    for (i = 1; i < count; i++) {
        if (sorted[i].Start < sorted[i - 1].End) {
            return DMSFZ_LAYOUT_OVERLAP;
        }
    }
    if (controlCount != 1) {
        return DMSFZ_LAYOUT_NO_CONTROL;
    }
    if (extents[controlIndex].Length < DMSFZ_LAYOUT_MIN_CONTROL_BYTES) {
        return DMSFZ_LAYOUT_CONTROL_TOO_SMALL;
    }
    if (overlayType == DMSFZ_LAYOUT_OVERLAY_DISK && overlayCount == 0) {
        return DMSFZ_LAYOUT_NO_OVERLAY_EXTENT;
    }

    layout->OverlayType = overlayType;
    layout->OverlayMb = overlayMb;
    layout->Flags = flags;
    layout->SectorSize = blobSector;
    layout->ExtentCount = count;
    layout->ControlIndex = controlIndex;
    layout->OverlayExtentCount = overlayCount;
    layout->PassThroughBytes = passBytes;
    layout->OverlayBytes = overlayBytes;
    {
        /* In place: the write index never passes the read index. */
        uint32_t ranges = 1;
        for (i = 1; i < count; i++) {
            if (layout->Ranges[ranges - 1].End == sorted[i].Start) {
                layout->Ranges[ranges - 1].End = sorted[i].End;
            } else {
                layout->Ranges[ranges++] = sorted[i];
            }
        }
        layout->RangeCount = ranges;
    }
    return DMSFZ_LAYOUT_OK;
}

uint64_t DmsfzLayoutNextSegment(const DMSFZ_LAYOUT *layout, uint64_t offset, uint64_t remaining, int *passThrough)
{
    uint32_t low = 0;
    uint32_t high = layout->RangeCount;

    /* The first range that ends after `offset` (End is increasing because the ranges are disjoint and sorted). */
    while (low < high) {
        uint32_t mid = low + (high - low) / 2u;
        if (layout->Ranges[mid].End > offset) {
            high = mid;
        } else {
            low = mid + 1u;
        }
    }
    if (low == layout->RangeCount) {
        *passThrough = 0;
        return remaining;
    }
    if (layout->Ranges[low].Start <= offset) {
        uint64_t inside = layout->Ranges[low].End - offset;
        *passThrough = 1;
        return inside < remaining ? inside : remaining;
    } else {
        uint64_t gap = layout->Ranges[low].Start - offset;
        *passThrough = 0;
        return gap < remaining ? gap : remaining;
    }
}

DMSFZ_RANGE_CLASS DmsfzLayoutClassify(const DMSFZ_LAYOUT *layout, uint64_t offset, uint64_t length)
{
    int pass = 0;
    uint64_t first;

    if (length == 0) {
        return DMSFZ_RANGE_NONE_PASS;
    }
    first = DmsfzLayoutNextSegment(layout, offset, length, &pass);
    if (first < length) {
        return DMSFZ_RANGE_MIXED;
    }
    return pass ? DMSFZ_RANGE_ALL_PASS : DMSFZ_RANGE_NONE_PASS;
}
