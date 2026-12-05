/*
 * CRC32C (Castagnoli, polynomial 0x1EDC6F41, reflected 0x82F63B78).
 * Initial value 0xFFFFFFFF, final XOR 0xFFFFFFFF (the iSCSI / RFC 3720 variant).
 * Check value: crc32c("123456789") == 0xE3069283.
 */
#ifndef DMSFZ_CRC32C_H
#define DMSFZ_CRC32C_H

#include <stddef.h>
#include <stdint.h>

#ifdef __cplusplus
extern "C" {
#endif

/* CRC32C of a buffer. */
uint32_t dmsfz_crc32c(const void *data, size_t length);

/* Continue a CRC32C: `crc` is the finished value of everything hashed so far
 * (0 for an empty prefix), so extend(extend(0, a), b) == crc32c(a || b). */
uint32_t dmsfz_crc32c_extend(uint32_t crc, const void *data, size_t length);

#ifdef __cplusplus
}
#endif

#endif /* DMSFZ_CRC32C_H */
