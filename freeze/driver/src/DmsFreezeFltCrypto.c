/*
 * DMS Freeze volume filter: encryption of the disk overlay (DRIVER_DESIGN.md section 16).
 *
 * The overlay's blocks are written to an extent of the very volume that is protected, so whatever the frozen session wrote (documents,
 * credentials, memory-mapped secrets) would otherwise sit in clear on disk. Every byte of overlay DATA is therefore encrypted with
 * AES-256-XTS under a 512-bit key drawn from the system RNG when the overlay is created. The key exists only in non-paged memory (the key
 * objects CNG fills live in buffers allocated here), is never stored anywhere and is wiped when the volume stops. After a restart the old
 * key is gone, so the previous session's blocks are unreadable even though the file still holds them. The data unit is 512 bytes and its
 * number is the byte offset in the overlay medium divided by 512, so any sector-aligned request can be processed and each sector has its
 * own tweak.
 *
 * Not encrypted by design: the 4 KiB header at the start of the overlay medium (written by the storage engine's disk backend): it holds
 * the volume id (a hash of the device instance id), sizes, the session generation and a random boot id, which are identification and
 * contain no user data and no key material. It is what lets the next session classify and discard the file.
 *
 * Resident code is required for a frozen system volume: its worker must not fault on pageable code, which would have to be read from the very
 * volume the worker is serving. CNG code is resident only for providers opened with BCRYPT_PROV_DISPATCH. The wrapper proves the cipher at creation (encrypts and decrypts a test pattern) and uses the first mode that round-trips:
 *   mode 0: CNG "XTS-AES", dispatch-level provider, per-512-byte calls,
 *   mode 1: our own XTS (DmsFreezeFltXts.c) over CNG "AES" in ECB mode, dispatch-level provider (identical ciphertext to mode 0),
 *   mode 2: CNG "XTS-AES", ordinary (pageable) provider, per-512-byte calls,
 *   mode 3: the same, one call per request.
 * Modes 2 and 3 are refused for the system volume; there a creation failure reports the NTSTATUS and the call of every failed trial in the
 * DMSFZ_CRYPTO_REPORT. Lessons recorded here: CNG XTS-AES needs the data unit size (BCRYPT_MESSAGE_BLOCK_LENGTH, 512) set on the key and an
 * 8-byte IV (the data unit number); 0.3.0/0.3.1 did neither and every overlay write failed with STATUS_INVALID_PARAMETER (user-mode harness,
 * tests\test_overlay_io.c). In the first kernel run of 0.3.2 mode 0 still failed its self-test; the report says where.
 */
#include "DmsFreezeFlt.h"

#include <bcrypt.h>

/*
 * Flags of BCryptEncrypt/BCryptDecrypt: 0 in every mode, the same in the kernel and in the host test. 0.3.0 to 0.3.3 passed BCRYPT_BUFFERS_LOCKED_FLAG
 * in the dispatch-level modes; that is NOT a valid flag for these calls (symmetric keys accept 0 or BCRYPT_BLOCK_PADDING): both user-mode and kernel CNG
 * answer STATUS_INVALID_PARAMETER, which is what the kernel lab run of 0.3.3 recorded (call 7 = encrypt, status 0xC000000D, modes 0 and 1). A dispatch-level
 * provider needs no flag on the calls; its buffers are non-paged anyway.
 */
#define DMSFZ_CNG_CRYPT_FLAGS 0u
#ifdef DMSFZ_HOST_TEST
/* User mode refuses BCRYPT_PROV_DISPATCH when opening a provider. */
#define DMSFZ_CNG_DISPATCH_FLAG 0u
/* Test hook: only this mode is tried (0xFFFFFFFF = all, in order). */
ULONG DmsfzCryptoForceMode = 0xFFFFFFFFu;
#else
#define DMSFZ_CNG_DISPATCH_FLAG BCRYPT_PROV_DISPATCH
#endif

#define DMSFZ_CRYPTO_TAG 'cZFD'
#define DMSFZ_XTS_UNIT 512u
#define DMSFZ_XTS_KEY_BYTES 64u
#define DMSFZ_CRYPTO_SCRATCH_BYTES (64u * 1024u)

typedef struct _DMSFZ_CRYPTO_BACKEND {
    dmsfz_overlay_backend Inner;
    BCRYPT_ALG_HANDLE Algorithm;
    BCRYPT_KEY_HANDLE Key;
    PUCHAR KeyObject;
    ULONG KeyObjectBytes;
    PDMSFZ_XTS Xts;             /* mode 1 */
    PUCHAR Scratch;
    FAST_MUTEX ScratchLock;
    ULONG CryptFlags;           /* flags of BCryptEncrypt / BCryptDecrypt for the active mode */
    BOOLEAN WholeBuffer;        /* mode 3: one call per request */
    ULONG FailedCall;           /* DMSFZ_CALL_* of the last failure inside the cipher */
    PDMSFZ_IO_DIAG Diag;
} DMSFZ_CRYPTO_BACKEND, *PDMSFZ_CRYPTO_BACKEND;

NTSTATUS DmsfzCryptoRandom(_Out_writes_bytes_(length) PVOID buffer, _In_ ULONG length)
{
    return BCryptGenRandom(NULL, (PUCHAR)buffer, length, BCRYPT_USE_SYSTEM_PREFERRED_RNG);
}

/*
 * One CNG XTS call over `count` bytes (a multiple of 512). The tweak is the 64-bit little-endian data unit number of the first unit, passed as
 * an 8-byte IV, and the key's BCRYPT_MESSAGE_BLOCK_LENGTH is 512 (both are required by CNG, see the header comment).
 */
static NTSTATUS DmsfzCryptoCall(_In_ PDMSFZ_CRYPTO_BACKEND crypto, _In_ BOOLEAN encrypt, _In_ ULONG64 unit,
    _In_reads_bytes_(count) const UCHAR *input, _Out_writes_bytes_(count) PUCHAR output, _In_ ULONG count)
{
    UCHAR tweak[8] = { 0 };
    ULONG produced = 0;

    for (ULONG i = 0; i < sizeof(tweak); i++) {
        tweak[i] = (UCHAR)(unit >> (8 * i));
    }
    NTSTATUS status = encrypt
        ? BCryptEncrypt(crypto->Key, (PUCHAR)input, count, NULL, tweak, sizeof(tweak), output, count, &produced, crypto->CryptFlags)
        : BCryptDecrypt(crypto->Key, (PUCHAR)input, count, NULL, tweak, sizeof(tweak), output, count, &produced, crypto->CryptFlags);
    if (NT_SUCCESS(status) && produced != count) {
        status = STATUS_UNSUCCESSFUL;
    }
    if (!NT_SUCCESS(status)) {
        crypto->FailedCall = encrypt ? DMSFZ_CALL_ENCRYPT : DMSFZ_CALL_DECRYPT;
    }
    return status;
}

/* `length` is a multiple of 512; `offset` is the byte offset in the overlay medium. In place when input == output. */
static dmsfz_status DmsfzCryptoUnits(_In_ PDMSFZ_CRYPTO_BACKEND crypto, _In_ BOOLEAN encrypt, _In_ ULONG64 offset,
    _In_reads_bytes_(length) const UCHAR *input, _Out_writes_bytes_(length) PUCHAR output, _In_ ULONG length)
{
    NTSTATUS status = STATUS_SUCCESS;

    if (crypto->Xts != NULL) {
        ULONG call = 0;
        if (length != 0) {
            status = DmsfzXtsCrypt(crypto->Xts, encrypt, offset / DMSFZ_XTS_UNIT, input, output, length, &call);
            if (!NT_SUCCESS(status)) {
                crypto->FailedCall = call;
            }
        }
    } else if (crypto->WholeBuffer) {
        if (length != 0) {
            status = DmsfzCryptoCall(crypto, encrypt, offset / DMSFZ_XTS_UNIT, input, output, length);
        }
    } else {
        for (ULONG64 done = 0; NT_SUCCESS(status) && done + DMSFZ_XTS_UNIT <= length; done += DMSFZ_XTS_UNIT) {
            status = DmsfzCryptoCall(crypto, encrypt, (offset + done) / DMSFZ_XTS_UNIT, input + done, output + done, DMSFZ_XTS_UNIT);
        }
    }
    if (!NT_SUCCESS(status)) {
        DmsfzDiagRecord(crypto->Diag, encrypt ? DMSFZ_STEP_ENCRYPT : DMSFZ_STEP_DECRYPT, status);
        return status == STATUS_INSUFFICIENT_RESOURCES ? DMSFZ_STATUS_INSUFFICIENT_RESOURCES : DMSFZ_STATUS_OVERLAY_IO_ERROR;
    }
    return DMSFZ_STATUS_OK;
}

static dmsfz_status DmsfzEncryptedRead(void *context, uint64_t offset, void *buffer, size_t length)
{
    PDMSFZ_CRYPTO_BACKEND crypto = (PDMSFZ_CRYPTO_BACKEND)context;

    if ((offset % DMSFZ_XTS_UNIT) != 0 || (length % DMSFZ_XTS_UNIT) != 0 || length > MAXULONG) {
        DmsfzDiagRecord(crypto->Diag, DMSFZ_STEP_PARAMETER, STATUS_INVALID_PARAMETER);
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }
    dmsfz_status status = crypto->Inner.read(crypto->Inner.context, offset, buffer, length);
    if (status != DMSFZ_STATUS_OK) {
        return status;
    }
    /* Decrypt in the caller's buffer: the read path allocates nothing. */
    return DmsfzCryptoUnits(crypto, FALSE, offset, (const UCHAR *)buffer, (PUCHAR)buffer, (ULONG)length);
}

static dmsfz_status DmsfzEncryptedWrite(void *context, uint64_t offset, const void *buffer, size_t length)
{
    PDMSFZ_CRYPTO_BACKEND crypto = (PDMSFZ_CRYPTO_BACKEND)context;
    const UCHAR *source = (const UCHAR *)buffer;
    dmsfz_status status = DMSFZ_STATUS_OK;

    if ((offset % DMSFZ_XTS_UNIT) != 0 || (length % DMSFZ_XTS_UNIT) != 0) {
        DmsfzDiagRecord(crypto->Diag, DMSFZ_STEP_PARAMETER, STATUS_INVALID_PARAMETER);
        return DMSFZ_STATUS_INVALID_PARAMETER;
    }

    KeEnterCriticalRegion();
    ExAcquireFastMutexUnsafe(&crypto->ScratchLock);
    while (length > 0 && status == DMSFZ_STATUS_OK) {
        ULONG chunk = (ULONG)min(length, (size_t)DMSFZ_CRYPTO_SCRATCH_BYTES);
        status = DmsfzCryptoUnits(crypto, TRUE, offset, source, crypto->Scratch, chunk);
        if (status == DMSFZ_STATUS_OK) {
            status = crypto->Inner.write(crypto->Inner.context, offset, crypto->Scratch, chunk);
        }
        source += chunk;
        offset += chunk;
        length -= chunk;
    }
    ExReleaseFastMutexUnsafe(&crypto->ScratchLock);
    KeLeaveCriticalRegion();
    return status;
}

static dmsfz_status DmsfzEncryptedFlush(void *context)
{
    PDMSFZ_CRYPTO_BACKEND crypto = (PDMSFZ_CRYPTO_BACKEND)context;
    return crypto->Inner.flush(crypto->Inner.context);
}

static uint64_t DmsfzEncryptedMemory(void *context)
{
    PDMSFZ_CRYPTO_BACKEND crypto = (PDMSFZ_CRYPTO_BACKEND)context;
    uint64_t inner = crypto->Inner.memory_bytes != NULL ? crypto->Inner.memory_bytes(crypto->Inner.context) : 0;
    return inner + sizeof(*crypto) + DMSFZ_CRYPTO_SCRATCH_BYTES + crypto->KeyObjectBytes;
}

/* Destroys the key and the provider (not the scratch buffer, not the inner backend). */
static VOID DmsfzCryptoDropKey(_Inout_ PDMSFZ_CRYPTO_BACKEND crypto)
{
    if (crypto->Xts != NULL) {
        DmsfzXtsClose(crypto->Xts);
        crypto->Xts = NULL;
    }
    if (crypto->Key != NULL) {
        (VOID)BCryptDestroyKey(crypto->Key);
        crypto->Key = NULL;
    }
    if (crypto->Algorithm != NULL) {
        (VOID)BCryptCloseAlgorithmProvider(crypto->Algorithm, 0);
        crypto->Algorithm = NULL;
    }
    if (crypto->KeyObject != NULL) {
        /* The key schedule lives here: wipe it (the compiler may not remove this) before the memory goes back to the pool. */
        RtlSecureZeroMemory(crypto->KeyObject, crypto->KeyObjectBytes);
        ExFreePoolWithTag(crypto->KeyObject, DMSFZ_CRYPTO_TAG);
        crypto->KeyObject = NULL;
    }
}

static void DmsfzEncryptedDestroy(void *context)
{
    PDMSFZ_CRYPTO_BACKEND crypto = (PDMSFZ_CRYPTO_BACKEND)context;

    if (crypto->Inner.destroy != NULL) {
        crypto->Inner.destroy(crypto->Inner.context);
    }
    DmsfzCryptoDropKey(crypto);
    if (crypto->Scratch != NULL) {
        /* Holds ciphertext only, but is wiped like everything else here. */
        RtlSecureZeroMemory(crypto->Scratch, DMSFZ_CRYPTO_SCRATCH_BYTES);
        ExFreePoolWithTag(crypto->Scratch, DMSFZ_CRYPTO_TAG);
    }
    ExFreePoolWithTag(crypto, DMSFZ_CRYPTO_TAG);
}

/* A fresh random key (CNG XTS-AES, or our XTS when `own`) under a provider opened with `providerFlags`. Sets crypto->FailedCall on failure. */
static NTSTATUS DmsfzCryptoSetupKey(_Inout_ PDMSFZ_CRYPTO_BACKEND crypto, _In_ ULONG providerFlags, _In_ BOOLEAN own)
{
    UCHAR secret[DMSFZ_XTS_KEY_BYTES];
    ULONG propertyBytes = 0;

    DmsfzCryptoDropKey(crypto);
    crypto->FailedCall = 0;

    NTSTATUS status = DmsfzCryptoRandom(secret, sizeof(secret));
    if (!NT_SUCCESS(status)) {
        crypto->FailedCall = DMSFZ_CALL_RANDOM;
        return status;
    }

    if (own) {
        /* key1 || key2, 256 bits each */
        status = DmsfzXtsOpen(&crypto->Xts, secret, 32, DMSFZ_XTS_UNIT, providerFlags, crypto->CryptFlags, &crypto->FailedCall);
        RtlSecureZeroMemory(secret, sizeof(secret));
        return status;
    }

    status = BCryptOpenAlgorithmProvider(&crypto->Algorithm, BCRYPT_XTS_AES_ALGORITHM, NULL, providerFlags);
    if (!NT_SUCCESS(status)) {
        crypto->FailedCall = DMSFZ_CALL_OPEN_PROVIDER;
    }
    if (NT_SUCCESS(status)) {
        status = BCryptGetProperty(crypto->Algorithm, BCRYPT_OBJECT_LENGTH, (PUCHAR)&crypto->KeyObjectBytes,
            sizeof(crypto->KeyObjectBytes), &propertyBytes, 0);
        if (!NT_SUCCESS(status) || propertyBytes != sizeof(ULONG) || crypto->KeyObjectBytes == 0) {
            status = NT_SUCCESS(status) ? STATUS_UNSUCCESSFUL : status;
            crypto->FailedCall = DMSFZ_CALL_OBJECT_LENGTH;
        }
    }
    if (NT_SUCCESS(status)) {
        crypto->KeyObject = (PUCHAR)ExAllocatePool2(POOL_FLAG_NON_PAGED, crypto->KeyObjectBytes, DMSFZ_CRYPTO_TAG);
        if (crypto->KeyObject == NULL) {
            status = STATUS_INSUFFICIENT_RESOURCES;
            crypto->FailedCall = DMSFZ_CALL_ALLOCATE;
        }
    }
    if (NT_SUCCESS(status)) {
        status = BCryptGenerateSymmetricKey(crypto->Algorithm, &crypto->Key, crypto->KeyObject, crypto->KeyObjectBytes, secret,
            sizeof(secret), 0);
        if (!NT_SUCCESS(status)) {
            crypto->FailedCall = DMSFZ_CALL_GENERATE_KEY;
        }
    }
    RtlSecureZeroMemory(secret, sizeof(secret));   /* CNG copied the key into the key object */
    if (NT_SUCCESS(status)) {
        /* The data unit size. Without it BCryptEncrypt/BCryptDecrypt of XTS-AES answer STATUS_INVALID_PARAMETER. */
        ULONG unit = DMSFZ_XTS_UNIT;
        status = BCryptSetProperty(crypto->Key, BCRYPT_MESSAGE_BLOCK_LENGTH, (PUCHAR)&unit, sizeof(unit), 0);
        if (!NT_SUCCESS(status)) {
            crypto->FailedCall = DMSFZ_CALL_SET_BLOCK_LENGTH;
        }
    }
    if (!NT_SUCCESS(status)) {
        DmsfzCryptoDropKey(crypto);
    }
    return status;
}

/* Encrypts and decrypts a test pattern the way the overlay does. The diag receives the first failure; FailedCall says which call. */
static NTSTATUS DmsfzCryptoSelfTest(_Inout_ PDMSFZ_CRYPTO_BACKEND crypto)
{
    const ULONG bytes = 4u * DMSFZ_XTS_UNIT;
    PUCHAR plain = crypto->Scratch;
    PUCHAR cipher = crypto->Scratch + bytes;
    PUCHAR back = crypto->Scratch + 2u * bytes;

    for (ULONG i = 0; i < bytes; i++) {
        plain[i] = (UCHAR)(i * 7u + 3u);
    }
    if (DmsfzCryptoUnits(crypto, TRUE, 7u * DMSFZ_XTS_UNIT, plain, cipher, bytes) != DMSFZ_STATUS_OK) {
        return crypto->Diag != NULL ? (NTSTATUS)crypto->Diag->FirstStatus : STATUS_UNSUCCESSFUL;
    }
    if (RtlCompareMemory(plain, cipher, bytes) == bytes) {
        DmsfzDiagRecord(crypto->Diag, DMSFZ_STEP_ENCRYPT, STATUS_UNSUCCESSFUL);
        crypto->FailedCall = DMSFZ_CALL_COMPARE;
        return STATUS_UNSUCCESSFUL;
    }
    RtlCopyMemory(back, cipher, bytes);
    if (DmsfzCryptoUnits(crypto, FALSE, 7u * DMSFZ_XTS_UNIT, back, back, bytes) != DMSFZ_STATUS_OK) {
        return crypto->Diag != NULL ? (NTSTATUS)crypto->Diag->FirstStatus : STATUS_UNSUCCESSFUL;
    }
    if (RtlCompareMemory(plain, back, bytes) != bytes) {
        DmsfzDiagRecord(crypto->Diag, DMSFZ_STEP_DECRYPT, STATUS_UNSUCCESSFUL);
        crypto->FailedCall = DMSFZ_CALL_COMPARE;
        return STATUS_UNSUCCESSFUL;
    }
    RtlSecureZeroMemory(crypto->Scratch, 3u * bytes);
    return STATUS_SUCCESS;
}

/* Not leaks: the allocations are owned by *crypto, which the backend's destroy callback (or the failure path) frees. */
#pragma warning(push)
#pragma warning(disable: 28197)
NTSTATUS DmsfzCryptoWrapBackend(_In_ const dmsfz_platform *platform, _Inout_ dmsfz_overlay_backend *backend, _In_ BOOLEAN allowPassiveFallback,
    _In_opt_ PDMSFZ_IO_DIAG diag, _Out_ PDMSFZ_CRYPTO_REPORT report)
{
    UNREFERENCED_PARAMETER(platform);
    static const struct {
        ULONG ProviderFlags;
        ULONG CryptFlags;
        BOOLEAN Whole;
        BOOLEAN Passive;
        BOOLEAN Own;
    } attempts[] = {
        { DMSFZ_CNG_DISPATCH_FLAG, DMSFZ_CNG_CRYPT_FLAGS, FALSE, FALSE, FALSE },   /* mode 0 */
        { DMSFZ_CNG_DISPATCH_FLAG, DMSFZ_CNG_CRYPT_FLAGS, FALSE, FALSE, TRUE },    /* mode 1 */
        { 0, 0, FALSE, TRUE, FALSE },                                              /* mode 2 */
        { 0, 0, TRUE, TRUE, FALSE },                                               /* mode 3 */
    };

    RtlZeroMemory(report, sizeof(*report));
    PDMSFZ_CRYPTO_BACKEND crypto = (PDMSFZ_CRYPTO_BACKEND)ExAllocatePool2(POOL_FLAG_NON_PAGED, sizeof(*crypto), DMSFZ_CRYPTO_TAG);
    if (crypto == NULL) {
        return STATUS_INSUFFICIENT_RESOURCES;
    }
    ExInitializeFastMutex(&crypto->ScratchLock);
    crypto->Scratch = (PUCHAR)ExAllocatePool2(POOL_FLAG_NON_PAGED, DMSFZ_CRYPTO_SCRATCH_BYTES, DMSFZ_CRYPTO_TAG);

    NTSTATUS status = (crypto->Scratch == NULL) ? STATUS_INSUFFICIENT_RESOURCES : STATUS_SUCCESS;
    NTSTATUS firstFailure = STATUS_SUCCESS;
    DMSFZ_IO_DIAG trial;
    DmsfzDiagInitialize(&trial);
    crypto->Diag = &trial;   /* attempts are judged on their own; only a total failure reaches the volume's diag */

    if (NT_SUCCESS(status)) {
        status = STATUS_NOT_SUPPORTED; /* until a mode works */
        for (ULONG i = 0; i < RTL_NUMBER_OF(attempts); i++) {
#ifdef DMSFZ_HOST_TEST
            if (DmsfzCryptoForceMode != 0xFFFFFFFFu && DmsfzCryptoForceMode != i) {
                continue;
            }
#endif
            if (attempts[i].Passive && !allowPassiveFallback) {
                break;
            }
            crypto->CryptFlags = attempts[i].CryptFlags;
            crypto->WholeBuffer = attempts[i].Whole;
            NTSTATUS attempt = DmsfzCryptoSetupKey(crypto, attempts[i].ProviderFlags, attempts[i].Own);
            if (NT_SUCCESS(attempt)) {
                attempt = DmsfzCryptoSelfTest(crypto);
            }
            if (NT_SUCCESS(attempt)) {
                report->Mode = i;
                status = STATUS_SUCCESS;
                break;
            }
            if (report->Failures < DMSFZ_CRYPTO_MAX_TRIALS) {
                report->Trial[report->Failures].Mode = i;
                report->Trial[report->Failures].Call = crypto->FailedCall;
                report->Trial[report->Failures].Status = (LONG)attempt;
            }
            report->Failures++;
            if (NT_SUCCESS(firstFailure)) {
                firstFailure = attempt;
            }
            status = firstFailure;
            DmsfzDiagInitialize(&trial);
            if (attempt == STATUS_INSUFFICIENT_RESOURCES) {
                break;
            }
        }
    }
    crypto->Diag = diag;
    if (!NT_SUCCESS(status)) {
        /* Nothing is wrapped yet: release what exists. The inner backend stays with the caller. */
        DmsfzDiagRecord(diag, DMSFZ_STEP_ENCRYPT, status);
        crypto->Inner.destroy = NULL;
        DmsfzEncryptedDestroy(crypto);
        return status;
    }

    crypto->Inner = *backend;
    backend->context = crypto;
    backend->read = DmsfzEncryptedRead;
    backend->write = DmsfzEncryptedWrite;
    backend->flush = DmsfzEncryptedFlush;
    backend->destroy = DmsfzEncryptedDestroy;
    backend->memory_bytes = DmsfzEncryptedMemory;
    /* capacity_bytes is unchanged: the wrapper stores exactly the bytes the inner backend does. */
    return STATUS_SUCCESS;
}
#pragma warning(pop)
