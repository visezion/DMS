/*
 * Disk overlay backend: fixed-size slots over a file-like medium, preceded by a
 * header that identifies the session that owns the file.
 *
 * Safety model (see the design document):
 *   - The slot -> volume-block map exists only in RAM.  Nothing stored in the
 *     file can therefore be turned back into overlay data by any later session:
 *     there is no "reuse" or "merge" code path at all.
 *   - dmsfz_overlay_disk_create() reads the old header only to CLASSIFY what is
 *     being thrown away (telemetry), then unconditionally releases the old data
 *     area and writes a fresh header for the current session.
 *   - The header is a single 4096-byte write at offset 0; a torn header simply
 *     classifies as BAD_CRC at the next boot and is discarded like any other.
 */
#include "dmsfz_crc32c.h"
#include "dmsfz_engine.h"
#include "dmsfz_internal.h"

/* "DMSFZOVL" */
static const uint8_t k_overlay_magic[8] = { 'D', 'M', 'S', 'F', 'Z', 'O', 'V', 'L' };

#define HDR_OFF_MAGIC        0u
#define HDR_OFF_VERSION      8u
#define HDR_OFF_HEADER_SIZE  12u
#define HDR_OFF_VOLUME_ID    16u
#define HDR_OFF_VOLUME_SIZE  32u
#define HDR_OFF_SECTOR_SIZE  40u
#define HDR_OFF_BLOCK_SIZE   44u
#define HDR_OFF_GENERATION   48u
#define HDR_OFF_BOOT_ID      56u
#define HDR_OFF_CAPACITY     72u
#define HDR_OFF_DATA_OFFSET  80u
#define HDR_OFF_FLAGS        88u
#define HDR_OFF_CRC          124u

void dmsfz_overlay_header_encode(const dmsfz_overlay_header *header, uint8_t *out)
{
    memset(out, 0, DMSFZ_OVERLAY_HEADER_SIZE);
    memcpy(out + HDR_OFF_MAGIC, k_overlay_magic, sizeof(k_overlay_magic));
    dmsfz_put_le32(out + HDR_OFF_VERSION, header->version);
    dmsfz_put_le32(out + HDR_OFF_HEADER_SIZE, header->header_size);
    memcpy(out + HDR_OFF_VOLUME_ID, header->volume_id, 16);
    dmsfz_put_le64(out + HDR_OFF_VOLUME_SIZE, header->volume_size_bytes);
    dmsfz_put_le32(out + HDR_OFF_SECTOR_SIZE, header->sector_size);
    dmsfz_put_le32(out + HDR_OFF_BLOCK_SIZE, header->block_size);
    dmsfz_put_le64(out + HDR_OFF_GENERATION, header->session_generation);
    memcpy(out + HDR_OFF_BOOT_ID, header->boot_id, 16);
    dmsfz_put_le64(out + HDR_OFF_CAPACITY, header->capacity_bytes);
    dmsfz_put_le64(out + HDR_OFF_DATA_OFFSET, header->data_offset);
    dmsfz_put_le32(out + HDR_OFF_FLAGS, header->flags);
    dmsfz_put_le32(out + HDR_OFF_CRC, dmsfz_crc32c(out, HDR_OFF_CRC));
}

dmsfz_status dmsfz_overlay_header_decode(const uint8_t *in, dmsfz_overlay_header *header)
{
    if (memcmp(in + HDR_OFF_MAGIC, k_overlay_magic, sizeof(k_overlay_magic)) != 0) {
        return DMSFZ_STATUS_CORRUPT;
    }
    if (dmsfz_get_le32(in + HDR_OFF_HEADER_SIZE) != DMSFZ_OVERLAY_HEADER_SIZE) {
        return DMSFZ_STATUS_CORRUPT;
    }
    if (dmsfz_get_le32(in + HDR_OFF_CRC) != dmsfz_crc32c(in, HDR_OFF_CRC)) {
        return DMSFZ_STATUS_CORRUPT;
    }
    if (dmsfz_get_le32(in + HDR_OFF_VERSION) != DMSFZ_OVERLAY_VERSION) {
        return DMSFZ_STATUS_UNSUPPORTED;
    }

    header->version = dmsfz_get_le32(in + HDR_OFF_VERSION);
    header->header_size = dmsfz_get_le32(in + HDR_OFF_HEADER_SIZE);
    memcpy(header->volume_id, in + HDR_OFF_VOLUME_ID, 16);
    header->volume_size_bytes = dmsfz_get_le64(in + HDR_OFF_VOLUME_SIZE);
    header->sector_size = dmsfz_get_le32(in + HDR_OFF_SECTOR_SIZE);
    header->block_size = dmsfz_get_le32(in + HDR_OFF_BLOCK_SIZE);
    header->session_generation = dmsfz_get_le64(in + HDR_OFF_GENERATION);
    memcpy(header->boot_id, in + HDR_OFF_BOOT_ID, 16);
    header->capacity_bytes = dmsfz_get_le64(in + HDR_OFF_CAPACITY);
    header->data_offset = dmsfz_get_le64(in + HDR_OFF_DATA_OFFSET);
    header->flags = dmsfz_get_le32(in + HDR_OFF_FLAGS);
    return DMSFZ_STATUS_OK;
}

/* ------------------------------------------------------------------------ */

typedef struct disk_overlay {
    dmsfz_platform plat;
    dmsfz_file_ops file;
    uint64_t capacity;
    uint64_t data_offset;
} disk_overlay;

static dmsfz_status disk_range(const disk_overlay *d, uint64_t offset, size_t length,
                               uint64_t *file_offset)
{
    if (offset > d->capacity || (uint64_t)length > d->capacity - offset) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    if (dmsfz_add_overflow_u64(d->data_offset, offset, file_offset)) {
        return DMSFZ_STATUS_OVERFLOW;
    }
    return DMSFZ_STATUS_OK;
}

static dmsfz_status disk_read(void *context, uint64_t offset, void *buffer, size_t length)
{
    disk_overlay *d = (disk_overlay *)context;
    uint64_t at;
    dmsfz_status st = disk_range(d, offset, length, &at);

    if (st != DMSFZ_STATUS_OK) {
        return st;
    }
    return d->file.read(d->file.context, at, buffer, length);
}

static dmsfz_status disk_write(void *context, uint64_t offset, const void *buffer, size_t length)
{
    disk_overlay *d = (disk_overlay *)context;
    uint64_t at;
    dmsfz_status st = disk_range(d, offset, length, &at);

    if (st != DMSFZ_STATUS_OK) {
        return st;
    }
    return d->file.write(d->file.context, at, buffer, length);
}

static dmsfz_status disk_flush(void *context)
{
    disk_overlay *d = (disk_overlay *)context;
    return d->file.flush(d->file.context);
}

static uint64_t disk_memory_bytes(void *context)
{
    (void)context;
    return sizeof(disk_overlay);
}

static void disk_destroy(void *context)
{
    disk_overlay *d = (disk_overlay *)context;
    dmsfz_platform plat;

    if (d == NULL) {
        return;
    }
    plat = d->plat;
    dmsfz_mem_free(&plat, d, sizeof(*d), DMSFZ_TAG_DISK);
}

static int all_zero(const uint8_t *p, size_t n)
{
    size_t i;
    for (i = 0; i < n; i++) {
        if (p[i] != 0) {
            return 0;
        }
    }
    return 1;
}

/* Classifies the medium's previous content.  Never fails: anything unreadable
 * or unrecognisable is simply reported as such and discarded. */
static void classify_previous(const dmsfz_disk_overlay_config *cfg, uint8_t *scratch,
                              dmsfz_disk_overlay_info *info)
{
    uint64_t size = 0;
    size_t want;
    dmsfz_overlay_header hdr;
    dmsfz_status st;

    info->previous_state = DMSFZ_OVL_PREV_FRESH;
    info->previous_generation = 0;

    if (cfg->file.get_size(cfg->file.context, &size) != DMSFZ_STATUS_OK) {
        info->previous_state = DMSFZ_OVL_PREV_READ_ERROR;
        return;
    }
    if (size == 0) {
        return;
    }

    want = size < DMSFZ_OVERLAY_HEADER_SIZE ? (size_t)size : (size_t)DMSFZ_OVERLAY_HEADER_SIZE;
    memset(scratch, 0, DMSFZ_OVERLAY_HEADER_SIZE);
    if (cfg->file.read(cfg->file.context, 0, scratch, want) != DMSFZ_STATUS_OK) {
        info->previous_state = DMSFZ_OVL_PREV_READ_ERROR;
        return;
    }
    if (all_zero(scratch, DMSFZ_OVERLAY_HEADER_SIZE)) {
        return; /* blank header area: nothing was ever here */
    }
    if (want < DMSFZ_OVERLAY_HEADER_SIZE ||
        memcmp(scratch + HDR_OFF_MAGIC, k_overlay_magic, sizeof(k_overlay_magic)) != 0) {
        info->previous_state = DMSFZ_OVL_PREV_BAD_MAGIC;
        return;
    }

    st = dmsfz_overlay_header_decode(scratch, &hdr);
    if (st == DMSFZ_STATUS_CORRUPT) {
        info->previous_state = DMSFZ_OVL_PREV_BAD_CRC;
        return;
    }
    if (st == DMSFZ_STATUS_UNSUPPORTED) {
        info->previous_state = DMSFZ_OVL_PREV_BAD_VERSION;
        return;
    }

    info->previous_generation = hdr.session_generation;
    if (memcmp(hdr.volume_id, cfg->volume_id, 16) != 0 ||
        hdr.volume_size_bytes != cfg->volume_size_bytes || hdr.sector_size != cfg->sector_size ||
        hdr.block_size != cfg->block_size) {
        info->previous_state = DMSFZ_OVL_PREV_OTHER_VOLUME;
    } else if (hdr.session_generation < cfg->session_generation) {
        info->previous_state = DMSFZ_OVL_PREV_STALE_SESSION;
    } else if (hdr.session_generation > cfg->session_generation) {
        info->previous_state = DMSFZ_OVL_PREV_FUTURE_SESSION;
    } else if (memcmp(hdr.boot_id, cfg->boot_id, 16) == 0) {
        info->previous_state = DMSFZ_OVL_PREV_SAME_SESSION;
    } else {
        /* Same generation number but a different boot: not this session. */
        info->previous_state = DMSFZ_OVL_PREV_STALE_SESSION;
    }
}

dmsfz_status dmsfz_overlay_disk_create(const dmsfz_platform *platform,
                                       const dmsfz_disk_overlay_config *config,
                                       dmsfz_overlay_backend *out_backend,
                                       dmsfz_disk_overlay_info *out_info)
{
    disk_overlay *d;
    uint8_t *region;
    dmsfz_overlay_header hdr;
    dmsfz_disk_overlay_info info;
    uint64_t data_offset;
    uint64_t old_size = 0;

    if (!dmsfz_platform_is_valid(platform) || config == NULL || out_backend == NULL ||
        config->file.read == NULL || config->file.write == NULL || config->file.flush == NULL ||
        config->file.get_size == NULL) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    if ((config->sector_size != 512u && config->sector_size != 4096u) ||
        !dmsfz_is_pow2_u32(config->block_size) || config->block_size < config->sector_size ||
        config->block_size > DMSFZ_MAX_BLOCK_SIZE || config->capacity_bytes < config->block_size ||
        config->volume_size_bytes == 0) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    data_offset = config->block_size > DMSFZ_OVERLAY_HEADER_REGION ? config->block_size
                                                                    : DMSFZ_OVERLAY_HEADER_REGION;
    if (config->capacity_bytes > UINT64_MAX - data_offset) {
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    region = (uint8_t *)dmsfz_mem_alloc(platform, DMSFZ_OVERLAY_HEADER_REGION, DMSFZ_TAG_DISK);
    if (region == NULL) {
        return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
    }
    d = (disk_overlay *)dmsfz_mem_alloc_zero(platform, sizeof(*d), DMSFZ_TAG_DISK);
    if (d == NULL) {
        dmsfz_mem_free(platform, region, DMSFZ_OVERLAY_HEADER_REGION, DMSFZ_TAG_DISK);
        return DMSFZ_STATUS_INSUFFICIENT_RESOURCES;
    }

    /* 1. Find out what we are about to discard (diagnostics only). */
    memset(&info, 0, sizeof(info));
    classify_previous(config, region, &info);
    (void)config->file.get_size(config->file.context, &old_size);

    /* 2. Release the old data area.  Best effort: if it fails the stale bytes
     *    are merely wasted space, they can never be read back as overlay data. */
    if (old_size > data_offset && config->file.set_size != NULL &&
        config->file.set_size(config->file.context, data_offset) == DMSFZ_STATUS_OK) {
        info.truncated = 1;
    }

    /* 3. Write the new session's header and make it durable. */
    memset(&hdr, 0, sizeof(hdr));
    hdr.version = DMSFZ_OVERLAY_VERSION;
    hdr.header_size = DMSFZ_OVERLAY_HEADER_SIZE;
    memcpy(hdr.volume_id, config->volume_id, 16);
    hdr.volume_size_bytes = config->volume_size_bytes;
    hdr.sector_size = config->sector_size;
    hdr.block_size = config->block_size;
    hdr.session_generation = config->session_generation;
    memcpy(hdr.boot_id, config->boot_id, 16);
    hdr.capacity_bytes = config->capacity_bytes;
    hdr.data_offset = data_offset;
    hdr.flags = 0;

    memset(region, 0, DMSFZ_OVERLAY_HEADER_REGION);
    dmsfz_overlay_header_encode(&hdr, region);

    if (config->file.write(config->file.context, 0, region, DMSFZ_OVERLAY_HEADER_REGION) !=
            DMSFZ_STATUS_OK ||
        config->file.flush(config->file.context) != DMSFZ_STATUS_OK) {
        dmsfz_mem_free(platform, region, DMSFZ_OVERLAY_HEADER_REGION, DMSFZ_TAG_DISK);
        dmsfz_mem_free(platform, d, sizeof(*d), DMSFZ_TAG_DISK);
        return DMSFZ_STATUS_OVERLAY_IO_ERROR;
    }
    dmsfz_mem_free(platform, region, DMSFZ_OVERLAY_HEADER_REGION, DMSFZ_TAG_DISK);

    d->plat = *platform;
    d->file = config->file;
    d->capacity = config->capacity_bytes;
    d->data_offset = data_offset;

    out_backend->context = d;
    out_backend->capacity_bytes = d->capacity;
    out_backend->read = disk_read;
    out_backend->write = disk_write;
    out_backend->flush = disk_flush;
    out_backend->destroy = disk_destroy;
    out_backend->memory_bytes = disk_memory_bytes;
    if (out_info != NULL) {
        *out_info = info;
    }
    return DMSFZ_STATUS_OK;
}
