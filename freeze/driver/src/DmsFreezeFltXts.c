/*
 * DMS Freeze volume filter: XTS-AES (IEEE Std 1619-2007) built on CNG's AES in ECB mode.
 *
 * Why: CNG's own "XTS-AES" did not work at dispatch level in the kernel (lab run of 0.3.2), and the frozen system volume's worker must use only
 * resident CNG code (provider opened with BCRYPT_PROV_DISPATCH), which is documented for AES. ECB is the one mode that lets us build the
 * XTS construction ourselves with whole-buffer calls:
 *     T0 = AES_K2(data unit number as a 128-bit little-endian integer)
 *     T(j+1) = T(j) * alpha in GF(2^128) (x^128 + x^7 + x^2 + x + 1, little-endian bytes)
 *     C(j) = AES_K1(P(j) xor T(j)) xor T(j)           (decryption: AES_K1 inverse)
 * Units here are whole 16-byte blocks (512 bytes for the overlay), so no ciphertext stealing is needed. The output is identical to CNG's XTS-AES
 * for the same key (key1 || key2) and data unit numbers, and to the IEEE 1619 vectors: both are tested in driver\tests\test_overlay_io.c.
 *
 * Per data unit: one ECB call for the tweak (16 bytes) and one over the whole unit. All buffers are on the stack or non-paged (the key objects).
 */
#include "DmsFreezeFlt.h"

#include <bcrypt.h>

#define DMSFZ_XTS_TAG 'xZFD'
#define DMSFZ_XTS_MAX_UNIT 512u

struct _DMSFZ_XTS {
    BCRYPT_ALG_HANDLE Algorithm;
    BCRYPT_KEY_HANDLE Key1;
    BCRYPT_KEY_HANDLE Key2;
    PUCHAR Object1;
    PUCHAR Object2;
    ULONG ObjectBytes;
    ULONG Unit;
    ULONG CryptFlags;
};

VOID DmsfzXtsClose(_In_ __drv_freesMem(Mem) PDMSFZ_XTS xts)
{
    if (xts->Key1 != NULL) {
        (VOID)BCryptDestroyKey(xts->Key1);
    }
    if (xts->Key2 != NULL) {
        (VOID)BCryptDestroyKey(xts->Key2);
    }
    if (xts->Algorithm != NULL) {
        (VOID)BCryptCloseAlgorithmProvider(xts->Algorithm, 0);
    }
    if (xts->Object1 != NULL) {
        RtlSecureZeroMemory(xts->Object1, xts->ObjectBytes);
        ExFreePoolWithTag(xts->Object1, DMSFZ_XTS_TAG);
    }
    if (xts->Object2 != NULL) {
        RtlSecureZeroMemory(xts->Object2, xts->ObjectBytes);
        ExFreePoolWithTag(xts->Object2, DMSFZ_XTS_TAG);
    }
    ExFreePoolWithTag(xts, DMSFZ_XTS_TAG);
}

/* Not leaks: everything allocated here is owned by *xts, released by DmsfzXtsClose (or on the failure path below). */
#pragma warning(push)
#pragma warning(disable: 28197 6014)
NTSTATUS DmsfzXtsOpen(_Outptr_ PDMSFZ_XTS *result, _In_reads_bytes_(2 * halfBytes) const UCHAR *key, _In_ ULONG halfBytes, _In_ ULONG unitBytes,
    _In_ ULONG providerFlags, _In_ ULONG cryptFlags, _Out_ PULONG failedCall)
{
    ULONG propertyBytes = 0;
    NTSTATUS status;

    *result = NULL;
    *failedCall = 0;
    if ((halfBytes != 16 && halfBytes != 32) || unitBytes == 0 || (unitBytes % 16) != 0 || unitBytes > DMSFZ_XTS_MAX_UNIT) {
        *failedCall = DMSFZ_CALL_GENERATE_KEY;
        return STATUS_INVALID_PARAMETER;
    }
    PDMSFZ_XTS xts = (PDMSFZ_XTS)ExAllocatePool2(POOL_FLAG_NON_PAGED, sizeof(*xts), DMSFZ_XTS_TAG);
    if (xts == NULL) {
        *failedCall = DMSFZ_CALL_ALLOCATE;
        return STATUS_INSUFFICIENT_RESOURCES;
    }
    xts->Unit = unitBytes;
    xts->CryptFlags = cryptFlags;

    status = BCryptOpenAlgorithmProvider(&xts->Algorithm, BCRYPT_AES_ALGORITHM, NULL, providerFlags);
    if (!NT_SUCCESS(status)) {
        *failedCall = DMSFZ_CALL_OPEN_PROVIDER;
    }
    if (NT_SUCCESS(status)) {
        /* Before any key exists: the chaining mode is inherited by keys created afterwards. */
        status = BCryptSetProperty(xts->Algorithm, BCRYPT_CHAINING_MODE, (PUCHAR)BCRYPT_CHAIN_MODE_ECB, sizeof(BCRYPT_CHAIN_MODE_ECB), 0);
        if (!NT_SUCCESS(status)) {
            *failedCall = DMSFZ_CALL_SET_CHAIN_MODE;
        }
    }
    if (NT_SUCCESS(status)) {
        status = BCryptGetProperty(xts->Algorithm, BCRYPT_OBJECT_LENGTH, (PUCHAR)&xts->ObjectBytes, sizeof(xts->ObjectBytes), &propertyBytes, 0);
        if (!NT_SUCCESS(status) || propertyBytes != sizeof(ULONG) || xts->ObjectBytes == 0) {
            status = NT_SUCCESS(status) ? STATUS_UNSUCCESSFUL : status;
            *failedCall = DMSFZ_CALL_OBJECT_LENGTH;
        }
    }
    if (NT_SUCCESS(status)) {
        xts->Object1 = (PUCHAR)ExAllocatePool2(POOL_FLAG_NON_PAGED, xts->ObjectBytes, DMSFZ_XTS_TAG);
        xts->Object2 = (PUCHAR)ExAllocatePool2(POOL_FLAG_NON_PAGED, xts->ObjectBytes, DMSFZ_XTS_TAG);
        if (xts->Object1 == NULL || xts->Object2 == NULL) {
            status = STATUS_INSUFFICIENT_RESOURCES;
            *failedCall = DMSFZ_CALL_ALLOCATE;
        }
    }
    if (NT_SUCCESS(status)) {
        status = BCryptGenerateSymmetricKey(xts->Algorithm, &xts->Key1, xts->Object1, xts->ObjectBytes, (PUCHAR)key, halfBytes, 0);
        if (NT_SUCCESS(status)) {
            status = BCryptGenerateSymmetricKey(xts->Algorithm, &xts->Key2, xts->Object2, xts->ObjectBytes, (PUCHAR)key + halfBytes, halfBytes, 0);
        }
        if (!NT_SUCCESS(status)) {
            *failedCall = DMSFZ_CALL_GENERATE_KEY;
        }
    }
    if (!NT_SUCCESS(status)) {
        DmsfzXtsClose(xts);
        return status;
    }
    *result = xts;
    return STATUS_SUCCESS;
}
#pragma warning(pop)

/* t = t * alpha in GF(2^128), the 16 bytes as a little-endian integer. */
static VOID DmsfzXtsDouble(_Inout_updates_bytes_(16) UCHAR *t)
{
    UCHAR carry = 0;
    for (ULONG i = 0; i < 16; i++) {
        UCHAR next = (UCHAR)(t[i] >> 7);
        t[i] = (UCHAR)((t[i] << 1) | carry);
        carry = next;
    }
    if (carry != 0) {
        t[0] ^= 0x87;
    }
}

/* The loop bound (done + unitBytes <= length) keeps every access inside input and output; the analyzer cannot follow it through the unit size. */
#pragma warning(push)
#pragma warning(disable: 6385 6386 6001)
NTSTATUS DmsfzXtsCrypt(_In_ PDMSFZ_XTS xts, _In_ BOOLEAN encrypt, _In_ ULONG64 unit, _In_reads_bytes_(length) const UCHAR *input,
    _Out_writes_bytes_(length) PUCHAR output, _In_ ULONG length, _Out_ PULONG failedCall)
{
    UCHAR tweaks[DMSFZ_XTS_MAX_UNIT] = { 0 };
    ULONG produced = 0;
    const ULONG unitBytes = xts->Unit;

    *failedCall = 0;
    _Analysis_assume_(unitBytes != 0 && unitBytes <= DMSFZ_XTS_MAX_UNIT && (unitBytes % 16) == 0);
    if ((length % unitBytes) != 0) {
        *failedCall = DMSFZ_CALL_ENCRYPT;
        return STATUS_INVALID_PARAMETER;
    }

    for (ULONG64 done = 0; done + unitBytes <= length; done += unitBytes, unit++) {
        UCHAR t[16] = { 0 };
        const UCHAR *source = input + done;
        PUCHAR target = output + done;

        for (ULONG i = 0; i < 8; i++) {
            t[i] = (UCHAR)(unit >> (8 * i));
        }
        /* T0 = AES_K2(unit number), always the encryption direction. */
        NTSTATUS status = BCryptEncrypt(xts->Key2, t, 16, NULL, NULL, 0, t, 16, &produced, xts->CryptFlags);
        if (!NT_SUCCESS(status) || produced != 16) {
            *failedCall = DMSFZ_CALL_ENCRYPT;
            return NT_SUCCESS(status) ? STATUS_UNSUCCESSFUL : status;
        }
        for (ULONG block = 0; block + 16 <= unitBytes; block += 16) {
            RtlCopyMemory(tweaks + block, t, 16);
            DmsfzXtsDouble(t);
        }
        for (ULONG i = 0; i < unitBytes; i++) {
            target[i] = (UCHAR)(source[i] ^ tweaks[i]);
        }
        status = encrypt
            ? BCryptEncrypt(xts->Key1, target, unitBytes, NULL, NULL, 0, target, unitBytes, &produced, xts->CryptFlags)
            : BCryptDecrypt(xts->Key1, target, unitBytes, NULL, NULL, 0, target, unitBytes, &produced, xts->CryptFlags);
        if (!NT_SUCCESS(status) || produced != unitBytes) {
            *failedCall = encrypt ? DMSFZ_CALL_ENCRYPT : DMSFZ_CALL_DECRYPT;
            return NT_SUCCESS(status) ? STATUS_UNSUCCESSFUL : status;
        }
        for (ULONG i = 0; i < unitBytes; i++) {
            target[i] ^= tweaks[i];
        }
    }
    return STATUS_SUCCESS;
}
#pragma warning(pop)
