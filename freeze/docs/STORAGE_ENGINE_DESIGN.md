# DMS Freeze: native storage engine, reference implementation

Status: **reference implementation, validated in user mode only.**
The Windows storage filter driver (`freeze/driver`) is blocked (no WDK, no signing certificate, no test
VMs; see `INTEGRATION_CONTRACT.md` section 0). Nothing in this document claims driver validation.
Section 14 lists exactly what was and was not validated.

Location: `freeze/storage-engine/`. Build and test: `freeze\storage-engine\build.cmd` (section 15).

---

## 1. What it is, and the invariants it exists to keep

A block-level **copy-on-write overlay core** in portable, kernel-compatible C17. One engine instance
protects one volume:

* **Frozen session**: every write to the protected volume is redirected into an overlay. A read returns
  overlay data for redirected blocks and baseline data for everything else. The overlay is discarded at
  every restoration boot, so the volume returns to its baseline.
* **Thawed session**: writes go to the base volume. That is decided **at boot, from the persistent control
  block (`dmsfz_ctl`)**, not by an engine instance. An engine instance has exactly one behaviour; there is no
  "thawed mode" inside it and no pass-through path.

| # | Invariant | Enforced by | Exercised by |
|---|---|---|---|
| I1 | The engine **cannot** write the baseline. | The base device is `dmsfz_base_ops { context, read }`. There is no write callback to call, so no code path, error path or full-overlay path can reach the base. | Compile-time check (`sizeof(dmsfz_base_ops)`), read-only memory pages / read-only file handle as the test base, SHA-256 of the base after every workload |
| I2 | A **full overlay never falls back to the base**. | `EXHAUSTED` state: all writes fail with `DMSFZ_STATUS_OVERLAY_FULL` before any other work. Reads and discards keep working. | `exhaustion_*`, `fuzz_limited_overlay`, `invariant_baseline_untouched` |
| I3 | A block's mapping is published **only after** the overlay data write that backs it succeeded. | Write path ordering (6.3); all fallible work happens before any overlay data is modified. | `fault_overlay_write_errors`, `fault_alloc_*`, MT tests |
| I4 | A previous session's overlay is **never reused or merged**. | The block map exists only in RAM; the disk backend unconditionally discards what it finds and writes a fresh header. | `restore_discards_overlay_*`, `overlay_header_*` |
| I5 | A torn or corrupted control-block write leaves the **previous committed state** readable; with no valid slot the state is **FROZEN**. | A/B slots, CRC32C, commit = write inactive slot + flush (sections 5.2, 9.3). | `ctl_torn_write_every_offset` (61,455 cases), `ctl_corruption_every_offset`, `ctl_both_invalid_fails_safe` |
| I6 | Every allocation can fail with no leak and no corruption. | Planning-before-mutation write path; lazily published map nodes; free paths never allocate. | `fault_alloc_every_nth`, `fault_alloc_at_every_position`, `fault_create_every_allocation` |

---

## 2. Layout and public API

```
freeze/storage-engine/
  build.cmd                     build + checks + tests + benchmark (MSVC only, no CMake needed)
  CMakeLists.txt                optional mirror of build.cmd (NOT validated here: CMake is not installed)
  include/
    dmsfz_types.h               status codes, platform shim, file-like medium
    dmsfz_crc32c.h              CRC32C
    dmsfz_engine.h              engine, base ops, overlay backends, events, statistics
    dmsfz_ctl.h                 persistent control block and boot decision
  src/
    dmsfz_atomic.h              atomics / bit scans on compiler intrinsics   (internal)
    dmsfz_internal.h            little-endian, checked arithmetic, shim wrappers (internal)
    dmsfz_crc32c.c              dmsfz_status.c
    dmsfz_blockmap.[ch]         lazy radix map: volume block -> overlay slot
    dmsfz_slots.[ch]            bitmap slot allocator
    dmsfz_overlay_ram.c         RAM backend (lazily allocated chunks)
    dmsfz_overlay_disk.c        file-backed slot store + session header
    dmsfz_engine.c              the engine (read / write / discard / flush / accounting)
    dmsfz_ctl.c                 control block (A/B slots) + boot transition
  tests/                        one user-mode test executable, no external dependencies
  tools/scan_core.py            static scan of the core (recursion, banned constructs); build.cmd runs it
  bench/bench_main.c            user-mode micro-benchmark
  build/                        outputs (gitignored)
```

Public API (all functions return `dmsfz_status`; codes are listed in `dmsfz_types.h`):

| Area | Functions / structures |
|---|---|
| Platform | `dmsfz_platform` (alloc, free, 6 lock callbacks, optional `now_ns`), `dmsfz_file_ops` (read, write, flush, get_size, set_size) |
| Engine | `dmsfz_engine_config_init`, `dmsfz_engine_create`, `dmsfz_engine_destroy`, `dmsfz_engine_read`, `dmsfz_engine_write`, `dmsfz_engine_flush`, `dmsfz_engine_discard`, `dmsfz_engine_get_overlay_status`, `dmsfz_engine_get_stats`, `dmsfz_engine_is_redirected` |
| Base | `dmsfz_base_ops` (read only) |
| Backends | `dmsfz_overlay_backend` (callbacks), `dmsfz_overlay_ram_create`, `dmsfz_overlay_disk_create` (+ `dmsfz_overlay_header_encode/decode`) |
| Telemetry | `dmsfz_overlay_status`, `dmsfz_engine_stats` (+ `dmsfz_latency_stats`), level events `dmsfz_overlay_event_fn`, latency hook `dmsfz_latency_fn` |
| Control block | `dmsfz_ctl_open/close/reload/get/commit`, `dmsfz_ctl_boot_transition`, `dmsfz_ctl_boot`, `dmsfz_ctl_record_encode/decode` |

Status codes: `OK`, `INVALID_PARAMETER`, `OUT_OF_RANGE`, `INSUFFICIENT_RESOURCES`, `OVERLAY_FULL`,
`BASE_IO_ERROR`, `OVERLAY_IO_ERROR`, `CTL_IO_ERROR`, `CORRUPT`, `UNSUPPORTED`, `BAD_STATE`, `OVERFLOW`.

Language subset (kernel-compatible): C17, no CRT heap or stdio, no `errno`, no recursion, no floating point,
no VLAs, no large stack buffers (deepest engine call chain, measured from the `/O2` assembly listing: write path
`dmsfz_engine_write` 48 + `write_impl` 128 + `write_chunk` 2,624 + deepest callee 80 = **2,880 bytes**; read path
about 400 bytes; discard about 550; shim callbacks excluded), 64-bit offsets, overflow-checked
arithmetic, explicit status codes. Allocation, locking, I/O and time come only through the shim.

---

## 3. What the kernel shim must provide

`dmsfz_platform` (copied into each engine/ctl object):

| Callback | Contract | Windows kernel mapping |
|---|---|---|
| `alloc(ctx, size, tag)` | Returns `NULL` on failure. **Nonpaged** memory. Never assumed zeroed. Must be callable wherever the engine is (see IRQL below). | `ExAllocatePool2(POOL_FLAG_NON_PAGED, size, tag)` (zeroing is harmless). For the 256-byte..4 KiB objects a lookaside list is appropriate. |
| `free(ctx, ptr, size, tag)` | `size` and `tag` are those passed to `alloc`. | `ExFreePoolWithTag` |
| `lock_create(ctx, kind)` / `lock_destroy` | Returns an opaque handle or `NULL`. `DMSFZ_LOCK_RW`: may be held across blocking I/O (stripe locks, delivery lock, ctl lock). `DMSFZ_LOCK_SHORT`: held only across bounded, non-blocking CPU work (the allocator lock); `shared == exclusive` is fine. | `RW`: `EX_PUSH_LOCK` or `ERESOURCE` (needs `KeEnterCriticalRegion`; <= APC_LEVEL). `SHORT`: a spin lock is acceptable, but then `alloc` must work at `DISPATCH_LEVEL` (it does for nonpaged pool). A push lock for both is simplest. |
| `lock_acquire/release_shared/exclusive` | Not recursive. | `ExAcquirePushLockSharedEx` etc. |
| `now_ns(ctx)` (optional) | Monotonic nanoseconds, statistics only. | `KeQueryPerformanceCounter` scaled |

`dmsfz_base_ops.read` and `dmsfz_file_ops.*` are **synchronous**. Rules the driver must follow:

1. **IRQL**: call the engine at `PASSIVE_LEVEL`. The reference design is: the dispatch routine queues every
   read/write/flush/unmap IRP to a worker thread and the worker calls the engine. The engine never raises
   IRQL itself and has no `KeRaiseIrql`-sensitive code, but stripe locks are held across I/O callbacks, so
   it cannot run at `DISPATCH_LEVEL`.
2. **No paging in the I/O path.** The engine code, its tables, the shim and every callback must be
   nonpaged (no `PAGED_CODE`, no `#pragma alloc_text(PAGE, ...)` for these). This matters most when the
   protected volume holds the pagefile: a page-out write arrives in the engine and must not need a page-in
   to complete. The RAM overlay must be nonpaged memory too; a RAM overlay of N GiB costs N GiB of nonpaged
   pool, which is why disk overlays are the production default.
3. **No recursion through the protected volume.** The overlay file (and the control block medium) must
   **not** be reached through the protected volume's own stack, or a write to the overlay would be
   redirected into the overlay again. Use a raw reserved extent/partition addressed with IRPs sent to the
   lower device, or a file on a *different*, unprotected volume. This is the single most important
   architecture constraint for the driver (section 18).
4. **Callbacks may not re-enter the same engine.** The level-event callback runs with only the delivery
   lock held; it may call the telemetry getters (`dmsfz_engine_get_overlay_status`, `dmsfz_engine_get_stats`),
   but it must not call `dmsfz_engine_read/write/discard/flush` on the same engine (the delivery lock is not
   recursive: that would deadlock) and must be quick. Base and overlay callbacks must not call back into the
   engine either.
5. **Fail closed.** If creating the engine for a frozen session fails (memory, overlay medium, header
   write), the driver must keep the volume write-protected (fail writes). It must never fall back to
   pass-through for a frozen session.
6. **Every write-capable path must be intercepted by the driver**, not only `IRP_MJ_WRITE`: UNMAP/TRIM
   (`IOCTL_STORAGE_MANAGE_DATA_SET_ATTRIBUTES`, SRB UNMAP), `WRITE SAME`, copy offload (ODX), `FORMAT`,
   `IOCTL_SCSI_PASS_THROUGH[_DIRECT]` and ATA pass-through, etc. The engine protects what is routed
   into it; routing is the driver's job. **Reads must be routed too**: a read that skips the filter (Windows 11
   BypassIO / direct-storage style reads, anything issued below the filter) returns baseline bytes for blocks the
   engine has redirected, so the driver must veto BypassIO and any similar bypass on protected volumes.
7. The control-block medium must lie **outside** every block range an engine protects: it is the one
   place that legitimately reaches the physical device and bypasses the overlay (section 5.2).

NTSTATUS mapping (suggested, to be confirmed in the VM lab):

| Engine status | NTSTATUS |
|---|---|
| `INVALID_PARAMETER` | `STATUS_INVALID_PARAMETER` |
| `OUT_OF_RANGE` | `STATUS_NONEXISTENT_SECTOR` (or `STATUS_INVALID_PARAMETER`) |
| `INSUFFICIENT_RESOURCES` | `STATUS_INSUFFICIENT_RESOURCES` (retryable: state is unchanged, see 6.7) |
| `OVERLAY_FULL` | `STATUS_DISK_FULL` |
| `BASE_IO_ERROR`, `OVERLAY_IO_ERROR` | `STATUS_DEVICE_DATA_ERROR` or the lower driver's own status |
| `CTL_IO_ERROR`, `CORRUPT`, `UNSUPPORTED` | driver-internal (fail closed) |

Engine level to the contract's `overlay.status`: `NORMAL`->`normal`, `WARNING`->`warning`,
`CRITICAL`->`critical`, `EXHAUSTED`->`exhausted` (effective_state `error`, error code `overlay_exhausted`).

---

## 4. Data structures

### 4.1 Vocabulary

* **sector**: 512 or 4096 bytes, the unit of request alignment.
* **block**: power of two, `>= sector`, default 4 KiB, at most 1 MiB. The unit of redirection.
* **slot**: one block-sized place in the overlay store. A redirected block owns exactly one slot.
* **stripe**: one of N (default 64, power of two, at most 64) reader/writer locks; block `b` uses stripe `b mod N`.
* **chunk** (lock window): at most N consecutive blocks of one request, processed under their stripe locks.

### 4.2 Engine instance (`struct dmsfz_engine`, 2,144 bytes + lock objects)

Geometry; copies of the platform/base/backend callbacks; N stripe locks + allocator lock + delivery lock
(66 lock objects at the default); the block map; the slot allocator; thresholds; the current usage
`level`; statistics (1,216 bytes). The effective capacity is `min(overlay_max / block, volume blocks)`,
so an overlay larger than the volume can never be exhausted.

### 4.3 Block map (`dmsfz_blockmap`): lazy radix tree

Maps volume block to 32-bit slot number (`0xFFFFFFFF` = not redirected).

```
 pointer levels (root + interior):  512 x 8-byte pointers  (4 KiB nodes, root sized to the volume)
 leaf:                               64 x 4-byte slot numbers (256 bytes)  covers 64 blocks
```

A 2 TiB volume with 4 KiB blocks (2^29 blocks) uses 3 pointer levels and a 32-entry root; **only the
256-byte root array exists at creation**. Nodes are created on first write to their region, published with
a compare-and-swap and read with acquire loads, and are **never freed before the engine is destroyed**, so
readers need no lock to traverse and a node pointer can never dangle. The slot entries inside a leaf are
protected by the stripe lock of the block they belong to. Discard skips whole missing subtrees in
O(height) (`skip_to` hint), so discarding a whole 2 TiB volume costs time proportional to the number of
existing leaves, not to the number of blocks (tested: `bm_2tib_sparse`, `engine_2tib_sparse_volume`).

### 4.4 Slot allocator (`dmsfz_slotmap`)

One bit per slot in lazily allocated 4 KiB pages (32,768 slots per page) plus a first-free hint.
Allocation scans forward from the hint; freeing lowers the hint, so freed slots are reused lowest first and
the used area stays dense (which keeps RAM chunks and the overlay file compact). Freeing a slot never
allocates (its bitmap page already exists), so **discard cannot fail for lack of memory**, and double frees
are detected. `limit` is the allocation horizon: normally the configured maximum, lowered when the backing
store reports it is physically full (6.6).

### 4.5 Overlay backends

A backend is a flat byte store of `capacity_bytes` with `read/write/flush/destroy` callbacks; the engine
carves it into block-sized slots at `slot * block_size`. It knows nothing about blocks, so any callback set
works (a raw-extent backend for the driver is just another implementation).

* **RAM**: a directory of `capacity/chunk` pointers (default chunk 1 MiB, 8 bytes per chunk) and chunks
  allocated on first write through the shim; allocation failure returns `INSUFFICIENT_RESOURCES` with the
  slot unpublished. Never-written areas read as zeros. Chunks are not returned before destroy. At most 2^24
  directory entries.
* **Disk** (a slot store over `dmsfz_file_ops`): header + slots, see 5.1.

---

## 5. On-disk formats (all little endian)

Both formats are serialised with explicit byte-offset helpers (no struct overlays, so no padding or
endianness assumptions).

### 5.1 Overlay file (disk backend)

```
offset 0x0000  header, 128 bytes
offset 0x0080  zero padding up to 4096                     (the header region is written as one 4096-byte write)
offset D       slot 0          D = data_offset = max(4096, block_size)
offset D + n*block_size   slot n
```

| Offset | Size | Field | Notes |
|---|---|---|---|
| 0 | 8 | magic | `"DMSFZOVL"` = `44 4D 53 46 5A 4F 56 4C` |
| 8 | 4 | format version | 1 |
| 12 | 4 | header size | 128 |
| 16 | 16 | volume id | GUID / serial supplied by the caller |
| 32 | 8 | volume size (bytes) | |
| 40 | 4 | sector size | |
| 44 | 4 | block size | |
| 48 | 8 | session generation | from `dmsfz_ctl` (boot generation) |
| 56 | 16 | boot id | random per boot, supplied by the caller |
| 72 | 8 | capacity (bytes of slot area) | |
| 80 | 8 | data offset D | |
| 88 | 4 | flags | 0 |
| 92 | 32 | reserved | zero |
| 124 | 4 | CRC32C of bytes [0, 124) | |

There is **no per-slot metadata and no persistent block map**. The overlay file is scratch space whose
only persistent artefact is the header, and the header exists to *identify and discard*, never to restore.

**Test vector** (also asserted by `overlay_header_vector_and_roundtrip`): volume id `00 11 22 .. EE FF`,
volume size 1 GiB, sector 512, block 4096, generation 7, boot id `A0 A1 .. AF`, capacity 256 MiB, data
offset 4096, flags 0:

```
0000  44 4d 53 46 5a 4f 56 4c 01 00 00 00 80 00 00 00
0010  00 11 22 33 44 55 66 77 88 99 aa bb cc dd ee ff
0020  00 00 00 40 00 00 00 00 00 02 00 00 00 10 00 00
0030  07 00 00 00 00 00 00 00 a0 a1 a2 a3 a4 a5 a6 a7
0040  a8 a9 aa ab ac ad ae af 00 00 00 10 00 00 00 00
0050  00 10 00 00 00 00 00 00 00 00 00 00 00 00 00 00
0060  00 00 00 00 00 00 00 00 00 00 00 00 00 00 00 00
0070  00 00 00 00 00 00 00 00 00 00 00 00 62 9a fb 5e
CRC32C(bytes 0..123) = 0x5EFB9A62   (stored at offset 124 as 62 9a fb 5e)
```

CRC32C is the Castagnoli polynomial (reflected `0x82F63B78`), init and final XOR `0xFFFFFFFF`. Check
values asserted by `crc32c_vectors`: `"123456789"` -> `0xE3069283`; 32 x `00` -> `0x8A9136AA`;
32 x `FF` -> `0x62A8AB43`; `00..1F` -> `0x46DD794E`; `1F..00` -> `0x113FDB5C` (RFC 3720 B.4). The vectors above
were computed with an independent Python implementation written from this layout, not from the C code.

**Classification of what a new session finds** (`dmsfz_disk_overlay_info.previous_state`, telemetry only;
every value is followed by the same action: discard and re-initialise):

| State | Meaning |
|---|---|
| `FRESH` | empty file, or an all-zero header area |
| `STALE_SESSION` | valid header, older generation (the normal case after every reboot), or same generation with a different boot id |
| `SAME_SESSION` | valid header, same generation **and** boot id (should be impossible; flagged) |
| `FUTURE_SESSION` | valid header, newer generation (control state rolled back?) |
| `OTHER_VOLUME` | valid header for a different volume id, size, sector size or block size |
| `BAD_VERSION` | valid CRC, unknown format version |
| `BAD_MAGIC` | not an overlay header (includes files shorter than 128 bytes) |
| `BAD_CRC` | magic matches but CRC does not: torn or corrupt header |
| `READ_ERROR` | the old header (or the file size) could not be read |

Creation sequence (`dmsfz_overlay_disk_create`): classify the old header (reads only) -> if the old file is
longer than `D`, `set_size(D)` to release the stale data (best effort; failure only wastes space, the bytes
are unreachable) -> write the 4096-byte header region -> flush. Failure of the header write or flush fails
creation with `OVERLAY_IO_ERROR`.

### 5.2 Control block (`dmsfz_ctl`)

An 8,192-byte region on a file-like medium: **slot A at offset 0, slot B at offset 4096**. Each slot is one
4096-byte image: a 64-byte record followed by zero padding. The slots are a full 4 KiB sector apart on
purpose: a torn write of one physical sector on a 4 Kn device cannot damage both copies.

| Offset | Size | Field | Notes |
|---|---|---|---|
| 0 | 8 | magic | `"DMSFZCTL"` |
| 8 | 4 | version | 1 |
| 12 | 4 | record size | 64 |
| 16 | 8 | sequence | monotonic; first commit is 1 |
| 24 | 8 | generation | boot/session generation |
| 32 | 4 | mode | 1 frozen, 2 thawed, 3 thawed for N restarts. **0 is invalid** so erased media never decode |
| 36 | 4 | thaw restarts remaining | >= 1 iff mode 3, else 0 |
| 40 | 4 | flags | stored verbatim, not interpreted (suggested: 1 locked, 2 maintenance, 4 audit-only, 8 emergency) |
| 44 | 16 | reserved | zero |
| 60 | 4 | CRC32C of bytes [0, 60) | |

A slot is trusted only if magic, record size, CRC, version and field values all check out. The CRC covers
only the 64-byte record; the padding is not covered (corruption there is harmless, and is tested as such).

**Test vector** (`ctl_record_vector_and_validation`): sequence 5, generation 42, mode 3, restarts 2,
flags 3:

```
0000  44 4d 53 46 5a 43 54 4c 01 00 00 00 40 00 00 00
0010  05 00 00 00 00 00 00 00 2a 00 00 00 00 00 00 00
0020  03 00 00 00 02 00 00 00 03 00 00 00 00 00 00 00
0030  00 00 00 00 00 00 00 00 00 00 00 00 b9 92 03 42
CRC32C(bytes 0..59) = 0x420392B9
```

The record written by the first boot of a blank medium (sequence 1, generation 1, FROZEN) ends with
`74 d9 f9 05` (CRC32C `0x05F9D974`), also asserted.

---

## 6. Algorithms

### 6.1 Request handling and lock order

Validation, in this order: alignment of offset and length to the sector size (`INVALID_PARAMETER`), then
range (`offset <= volume` and `length <= volume - offset`, overflow-safe, `OUT_OF_RANGE`), then NULL buffer.
A zero-length request succeeds. A request is split into **chunks** of at most N consecutive blocks
(default 64: 256 KiB at 4 KiB blocks). A chunk takes its stripe locks in **ascending stripe order**
(consecutive blocks map to consecutive stripes modulo N, so the set is a cyclic range; `[0, wrap)` is
taken before `[start, N)`), processes its blocks, releases in reverse order.

**Lock order (outermost first)**: `stripe[0..N-1]` ascending, then the allocator lock (bounded CPU work,
never held across I/O). The delivery lock for level events is only ever taken with **no other engine lock
held**. No thread ever waits for a lock while holding one that is later in this order, so the order is total
and cannot deadlock. The test shim verifies it at run time on every acquire and release (ascending creation
order, LIFO release) and a violation fails the test (`tp_env_check_clean`); the checker itself is tested
(`shim_lock_order_checker`).

### 6.2 Read

For each block of the chunk (shared stripe locks): look up the slot (leaf cached across a leaf's 64
blocks). Build **runs**: consecutive unmapped blocks form one base read; consecutive blocks with
consecutive slots form one overlay read; anything else starts a new run. Data goes straight into the
caller's buffer (no bounce buffer). Reads never allocate and never modify state. A 5-block redirected
region read back is one backend read; `base | overlay x5 | base` is three transfers (tested exactly).

### 6.3 Write (copy-on-write)

Per chunk, under **exclusive** stripe locks:

1. **Plan** (no side effects yet). For each block find, or create, its map entry (allocating nodes can fail).
   Classify: already redirected (**in place**); new and fully covered (**direct**); new and partially
   covered (**read-modify-write**, only the first/last block of a request can be partial).
2. Allocate scratch images for the (at most two) RMW blocks.
3. **Reserve** all new slots, all or nothing (`OVERLAY_FULL` / `INSUFFICIENT_RESOURCES`).
4. **Build images**: for each RMW block read the uncovered head/tail from the base and merge the request's
   bytes. All base reads happen here, before any overlay data is touched.
5. **Write data**, coalescing blocks whose overlay offsets and source bytes are both contiguous into one
   backend write (new blocks get consecutive slots when appending, so a multi-block write is one backend
   I/O). **After a run's write succeeds, publish the mapping of the new blocks in that run.** A partial
   write to an already redirected block overwrites only the affected sectors in its slot (the "merge with
   the current view" is implicit: it needs no read).
6. On any failure: slots reserved but not published are returned to the allocator; stripe locks released.

Consequences: a failure in steps 1-4 changes nothing at all. A failure in step 5 can leave earlier runs of
the same chunk applied (each block is wholly old or wholly new, except that an **in-place** overwrite that
fails mid-transfer can leave that block's sectors partly updated, exactly like a failed disk write). A
request spanning several chunks can fail between chunks: earlier chunks stay applied. The last block of a
volume whose size is not a multiple of the block size is "short": only its valid bytes are ever written or
read, and a write covering all valid bytes counts as a full-block write (no base read).

### 6.4 Discard (TRIM)

**A discard never reaches the base.** Reason: in a frozen session the filesystem may free (and TRIM) blocks
that are still *live in the baseline*; forwarding the TRIM would let the SSD destroy baseline data that the
restoration boot is supposed to bring back. The engine therefore handles it itself:

* Every block **completely covered** by the range has its overlay copy dropped: its slot is freed and the
  block reads as the baseline again. A short final block counts as covered when the range reaches the end of
  the volume.
* Blocks only **partially** covered keep their data (dropping them would resurrect baseline bytes inside a
  range the filesystem still owns).
* The result is always `OK` for a valid range: it needs no memory and no I/O.
* Why this is safe for filesystems: after a discard the range's content is undefined by definition, the
  baseline data is a legal "undefined" value, and no filesystem may depend on reading a discarded block
  without writing it first (a device that does not report read-zero-after-trim returns old data too).
* Benefit: space freed by deletes inside the frozen session is reclaimed and counted, so the overlay does
  not fill up with data the filesystem has already abandoned, and a full overlay can recover (6.6).
* `DMSFZ_ENGINE_FLAG_DISCARD_NOOP` acknowledges and ignores discards instead (content stays as it was; no
  reclamation). Both are safe; the default is "drop".

### 6.5 Flush

`dmsfz_engine_flush` flushes the overlay backend (RAM: nothing to do; file: `flush`). Guarantees:
**every write that completed before the call started is covered when it returns `OK`**; a write in flight
concurrently may or may not be. A failed flush returns `OVERLAY_IO_ERROR` and changes no state (data written
is still visible in the session). The base is never flushed (nothing in it was written). Flush is a
within-session ordering/durability aid only: because the overlay is discarded at the next restoration boot,
no recovery logic depends on it. A driver may implement FUA by a write followed by a flush.

### 6.6 Usage accounting, thresholds, and EXHAUSTED

`used = slots allocated`, `limit = allocation horizon`, thresholds in bytes (0 = 75% / 90% of the configured
maximum). Level (recomputed under the allocator lock on every change):

```
EXHAUSTED  limit < volume blocks  and  used >= limit      (no slot can be allocated)
CRITICAL   used_bytes >= critical threshold
WARNING    used_bytes >= warning threshold
NORMAL
```

**Behaviour in EXHAUSTED (the documented controlled state):**

* **Every write fails with `DMSFZ_STATUS_OVERLAY_FULL`**, including rewrites of already redirected blocks
  and partial writes; the check is the first thing a write does, so nothing is read from the base, nothing
  is allocated, and nothing is written anywhere. The volume behaves as a write-protected disk.
* **Reads continue** and are correct. **Discards continue** and free space. Flush works.
* Telemetry: `dmsfz_overlay_status.exhausted = 1`, `level = EXHAUSTED`, `rejected_full` counts refused writes,
  and a level event fires.
* **Recovery**: the state is level-triggered, not latched. Space freed by discards lowers `used` below the
  limit and writes resume. Otherwise the next restoration boot creates a fresh engine with an empty overlay.
  There is deliberately no "reset overlay" API: silently reverting redirected blocks to baseline under a
  mounted filesystem would corrupt it.
* A write that needs more blocks than are free (but not all of them) fails whole with `OVERLAY_FULL`
  without entering EXHAUSTED, as long as it fits in one lock window; larger requests can apply earlier
  windows first (6.3). Tested exactly (`exhaustion_partial_request`).
* **Physical exhaustion**: if the overlay medium reports `OVERLAY_FULL` before the configured limit is
  reached (disk full), the engine lowers `limit` to the lowest slot of the failed run. From then on that
  point is the capacity: EXHAUSTED exactly as above, and the file is never grown past it. This is
  conservative (a partially fitting run is not retried in smaller pieces).
* Why "all writes fail" and not "only writes that need a new block": the filesystem sees one consistent
  rule (the disk went read-only) instead of an arbitrary subset of its writes being refused, which keeps
  the on-"disk" state closest to a crash-consistent prefix of what it wrote.

**Level events** (`dmsfz_overlay_event_fn`): delivered synchronously on the causing thread after all engine
locks except the delivery lock are released, **in order and one step at a time** (a jump NORMAL -> EXHAUSTED
delivers three events), serialised. Each deliverer re-reads the current level under the delivery lock, so
a change made by any thread is delivered exactly once even while another thread's callback runs; changes
that cancel out before delivery are not reported. Verified under 8 racing writers with 64, 4 and 1
stripes (`exhaustion_concurrent_fill`: exactly 0->1, 1->2, 2->3).

### 6.7 Memory pressure

Allocation sites: engine/backend creation; in the write path only map nodes (lazy), RMW scratch images,
slot-bitmap pages and RAM chunks. **Reads, discards, flush, telemetry and every `dmsfz_ctl` operation after
open never allocate.** All map nodes, scratch images and slots a chunk needs are obtained *before* the chunk
modifies anything, so `INSUFFICIENT_RESOURCES` from those leaves state untouched and the request is safely
**retryable**. A RAM chunk allocation failure happens during the data phase: new blocks stay unpublished
(slot returned), in-place blocks unaffected. Verified by failing every Nth allocation (1, 2, 3, 4, 5, 7, 11,
13, 17, 23, 31, 47) and by failing each single allocation position of a workload in turn, with a model
comparison, `used_blocks == redirected blocks`, and a leak/size-mismatch check on every free.

---

## 7. Concurrency guarantees

* **Per-block atomicity**: a reader never observes a half-written block (stripe lock). Writers to blocks in
  different stripes proceed in parallel; readers share.
* **Read-after-write**: a read that starts after a write completed sees it.
* **No lost updates**: concurrent partial writes to different sectors of the same block both survive
  (test A: 8 writers each owning one sector of every block).
* A request is not atomic as a whole. (The implementation happens to make a request of at most N blocks
  atomic with respect to overlapping requests because it holds all its stripes; that is not part of the
  contract and is not tested.)
* Discards racing with reads and writes are safe: a slot is only freed while its block's stripe is held
  exclusive, so no reader can still be using it.
* Statistics are lock-free shared atomics. For **small requests** they are the measured scalability limit
  (section 16: 3.0x to 3.3x at 8 threads without them, about 1.2x with them); for large requests copy
  bandwidth dominates and they make no difference. A kernel port should shard them per processor.

---

## 8. Ordering and flush summary

| Event | Guarantee |
|---|---|
| Write completes (`OK`) | its blocks' data are in the backend and their mappings are published; every later read sees it |
| Mapping published | strictly after the backend write of its data succeeded (publication is the linearisation point for new blocks) |
| Failure of a write | per block old or new; unpublished slots returned; never touches the base |
| Flush returns `OK` | all writes completed before the call are flushed to the overlay medium |
| Overlay across reboot | discarded; no ordering requirement exists between sessions |
| Control-block commit | write inactive slot, then flush; only then is it committed (9.3) |

---

## 9. Crash and power-loss analysis

### 9.1 Baseline

The baseline is intact **by construction**: no code path of the engine writes it. Power loss, a crash, a
failed overlay or a full overlay can lose or corrupt overlay data, never baseline data. At the next boot
the overlay is discarded anyway (restoration), so a corrupt overlay has no consequence beyond the lost
session changes, which is the product's definition of frozen.

### 9.2 Overlay file

| Event | Outcome |
|---|---|
| Crash/power loss at any time in a session | Next boot: new generation; the old file is classified `STALE_SESSION` (or `BAD_*` if the header was torn) and discarded. No overlay data is ever read back. |
| Torn header write | header fails magic/CRC: `BAD_MAGIC`/`BAD_CRC`, discarded like any stale header |
| Crash between releasing old data and writing the header | old header + shorter file: `STALE_SESSION`, discarded |
| Torn data block | unreachable: no block map survives, and a slot is only readable after the engine wrote it in this session |
| Stale slot data inside the file | a new slot is always written in full (RMW writes the whole merged image) before it is mapped, so stale bytes are never exposed (`restore_discards_overlay_file` and the "truncate fails" case of `overlay_header_classification`) |

Residual: the old overlay's bytes remain in free disk space after truncation (no scrubbing); see limitations.

### 9.3 Control block

Commit of state N (written to the slot that is **not** the active one):

```
active slot X (sequence n) ---- write slot Y (sequence n+1, 4096 bytes) ---- flush ---- cache := Y committed
```

| Crash point | State read at next boot |
|---|---|
| before the write | X (n): old |
| during the write, any prefix of bytes reaching the medium | Y is invalid unless all 64 record bytes landed; X (n) stays valid: **old**, or **new** if the full record landed |
| after the write, before the flush | old or new depending on the device cache; both are valid committed states |
| after the flush | new |

Readers take the valid slot with the highest sequence. The commit never touches the active slot, so the
last committed record can only be lost by damage to that slot itself. `ctl_torn_write_every_offset` tears the
slot write after **every one of the 4,097 byte counts** (0..4096) in three ways (rest of the slot keeps its
old bytes / is 0x00 / is 0xFF), for histories of 0, 1, 2, 3 and 10 prior commits (61,455 cases), and requires
exactly: new state when the 64-byte record was complete, the previous committed state otherwise, the
fail-safe default when no committed state existed, and a working medium afterwards.
`ctl_corruption_every_offset` flips every byte of the newest slot after a complete commit (previous state
must come back for bytes in the record, newest state for padding), of the older slot (newest unaffected),
and damages both records (fail-safe default).

A **failed commit** (`CTL_IO_ERROR`) never advances the cached state, but the write may have reached the
medium (flush failed after a successful write): callers treat the outcome as unknown and call
`dmsfz_ctl_reload`. The next commit reuses the same target slot with the same next sequence number, so the
numbering stays consistent.

Two valid slots with the **same** sequence cannot be produced by the protocol; if they appear (corruption,
bug) the more protective (FROZEN) one wins, else slot A.

---

## 10. The fail-safe default: why FROZEN, not thawed

If neither slot is valid (never written, both torn or corrupt, wrong version, impossible values,
unreadable), `dmsfz_ctl_open` still succeeds and reports `source = DEFAULT`, mode **FROZEN**, no restarts,
generation 0. `dmsfz_ctl_boot` on top of it yields a FROZEN session and writes a fresh valid record, so the
medium heals.

Why frozen:

1. **The protection exists to stop unauthorised persistence.** If an unreadable control block meant
   "thawed", anyone able to zero or corrupt two sectors (or a disk fault in the wrong place) would turn
   protection off for the next boot, silently and persistently. With a frozen default the same event can
   only cost the *current session's* changes, which is the bounded, recoverable failure.
2. **It is visible and recoverable**: the engine reports `source = DEFAULT` and slot statuses; the DMS
   service raises an event and an operator re-issues the thaw. Recovery codes exist for the stuck case.
3. It matches the other fail-closed rules (a frozen session whose engine cannot be created keeps the volume
   write-protected, never pass-through).

The cost, stated honestly: a machine that was legitimately thawed and loses its control block comes back
frozen and discards the next session's changes until someone thaws it again. A burst of such discards is
preferred over an unbounded, silent loss of protection.

A countdown that cannot be persisted is not trusted either: if `dmsfz_ctl_boot` cannot commit the
decremented state, a `THAWED_RESTARTS` session degrades to a FROZEN session (so it cannot thaw an unbounded
number of boots); `FROZEN` and `THAWED` sessions are unaffected because nothing needs counting.

### 10.1 Boot transition (contract 1.4)

`dmsfz_ctl_boot_transition`: FROZEN -> frozen; THAWED -> thawed; `THAWED_RESTARTS n >= 1` -> thawed, `n-1`
remaining, mode becomes FROZEN when the count reaches 0, so **boots 1..N after the command are thawed and
boot N+1 is frozen** (verified for N = 1..12). Generation increments every boot (`OVERFLOW` instead of
wrapping). `THAWED_RESTARTS 0` is treated as frozen. The decision is made from the control block alone, so
protection is restored after N boots even if the service, the agent and the server are all gone.

### 10.2 Single writer

The A/B protocol assumes one writer. `dmsfz_ctl` serialises all operations with its own lock; if another
component (a service writing the medium directly) updates it, it must use the same code or call
`dmsfz_ctl_reload` first.

---

## 11. Memory overhead

| Component | Cost |
|---|---|
| Engine object | 2,144 bytes (of which statistics 1,216) + 66 lock objects (stripes + allocator + delivery) |
| Block map, **dense** (redirected blocks clustered) | 4 bytes/block (leaf entry) + 8 bytes per 64-block leaf + a 4 KiB pointer node per 32,768 blocks: **about 4.25 bytes per redirected block** = **1.06 MiB per GiB of overlay at 4 KiB blocks**, 68 KiB per GiB at 64 KiB blocks |
| Slot bitmap | 1 bit per slot = **32 KiB per GiB at 4 KiB blocks**, plus an 8-byte directory entry per 32,768 slots |
| **Total, dense, 4 KiB blocks** | **about 1.1 MiB per GiB (0.1%)** |
| Block map, **worst case** (every redirected block alone in its own 128 MiB region) | 256-byte leaf + (until the volume's interior nodes exist) a 4 KiB pointer node per block. Bounded: for a 2 TiB volume the 16,384 level-1 nodes cost at most **64 MiB** in total, plus 256 bytes per redirected block, e.g. **about 320 MiB for 4 GiB of fully scattered 4 KiB blocks (8%)**. |
| RAM backend | 8 bytes per MiB chunk of *capacity* (directory), chunk memory only for what was written, at most one partly used chunk of waste |
| Nothing is allocated per block of the volume up front | creation allocates the engine, 66 locks, a root of at most 4 KiB, a slot directory of `max_slots/32768 x 8` bytes (4 KiB for a 64 GiB overlay) |

Reported at run time as `map_memory_bytes` and `backend_memory_bytes` in `dmsfz_overlay_status`.
`bm_2tib_sparse` asserts the 2 TiB structure (3 levels, 32-entry root, nothing else at creation).
`engine_2tib_sparse_volume` measures the scattered worst case end to end: 400 writes spread over a 2 TiB
volume redirect 1,172 blocks and cost **1.8 MB** of map and bitmap memory (about 4.7 KB per scattered write,
in line with the worst-case estimate above), and discarding the whole 2 TiB afterwards takes **about 2 ms**.

---

## 12. Parameter limits

Sector 512 or 4096; block a power of two in `[sector, 1 MiB]` (default 4 KiB); lock stripes a power of two
at most 64; volume `<= 4 EiB` and a multiple of the sector size; overlay capacity at most `2^32 - 2` blocks
(slot numbers are 32 bit: 16 TiB at 4 KiB blocks); RAM backend at most `2^24` chunks. Misaligned requests
are rejected with `INVALID_PARAMETER` (also for a 512-byte-aligned request on a 4096-sector volume);
requests past the end with `OUT_OF_RANGE` (alignment is reported first); nothing wraps on 64-bit overflow.

---

## 13. Toolchain and the kernel-compatibility check

Everything is C17 (`/std:c17`) compiled with `/W4 /WX`.

* **`cl /kernel /W4 /WX /c` over every core source: works** on this host without WDK headers, because the
  core includes only `<stddef.h>`, `<stdint.h>`, `<string.h>` and `<intrin.h>` (atomics are the MSVC
  `_Interlocked*` intrinsics, bit scans `_BitScan*`). `build.cmd` runs it on every build.
* **Import check** (`build.cmd`): the `/kernel` objects are linked with `/NODEFAULTLIB`; the only symbols
  left unresolved must be `memcpy`, `memset`, `memcmp` (compiler intrinsics in a driver) and the `/GS`
  stack-cookie support (`__security_cookie`, `__security_check_cookie`, `__GSHandlerCheck`, which the WDK
  provides through `BufferOverflowFastFailK.lib`). Anything else (heap, stdio, any OS call) fails the build.
* **What this does not prove**: that the code builds and links against the real WDK headers and libraries
  (`ntddk.h`, `wdm.h`), passes Code Analysis for drivers, or behaves correctly under Driver Verifier. It
  proves the code is free of CRT/OS dependencies and accepted by the kernel-mode compiler mode.
* **Other checks done instead of the WDK**: `tools\scan_core.py` (run by `build.cmd` when Python is
  available: call-graph cycle scan, no floating point, CRT heap, stdio, `errno`, `alloca`, `setjmp`, hosted
  headers or VLAs in the core), `/analyze` (`build.cmd analyze`; verified to fire on a deliberately buggy
  snippet, so a clean result means something), and frame sizes from the assembly listing (section 2).
* **Architectures**: MSVC x64 is the only target verified. The atomics header has a GCC/Clang
  (`__atomic_*`) branch that was **not** compiled or run here, and deliberately `#error`s on any other MSVC
  architecture (ARM64 needs an explicit, tested acquire/release port).

---

## 14. What was validated in user mode, and what needs the driver and the VM lab

### 14.1 Validated here (user-mode harness, see section 15 for the numbers)

* Request semantics: read-through, write redirection, partial-block read-modify-write, multi-block and
  multi-window requests, sector sizes 512/4096 x block sizes 4 KiB/64 KiB, rejection of misaligned and
  out-of-range requests, 64-bit overflow edges, zero-length and NULL handling, the short final block.
* The baseline is never modified (I1): SHA-256 over the whole base after every workload, with the base on
  read-only memory pages or behind a read-only file handle, so an attempted write would fault or fail.
* Discard and flush semantics; usage accounting; threshold events in order; the EXHAUSTED state; physical
  out-of-space; recovery by discard; reads, discards and flush while exhausted.
* Session safety: reinitialisation with a new generation returns the baseline; every classification of an old
  overlay header (including a header corrupted at every single byte); stale data never reachable.
* Model-based randomised testing against a trivial shadow buffer over RAM, file-like and real-file overlays,
  memory and real-file bases, odd stripe counts, limited overlays (exact OVERLAY_FULL prediction).
* Concurrency (Windows threads): lost-update detection, torn-read detection, racing discards, racing
  threshold crossings, lock-order verification, deadlock watchdog.
* Memory pressure and I/O faults: every-Nth and every-single allocation failure, overlay write failures
  (clean, torn, garbled), base read failures, overlay read failures, flush failures, creation failures at
  every allocation, with a model comparison, accounting check and leak/size check after each.
* Control block: record vectors, A/B alternation, power loss at every byte offset of a slot write (three fill
  patterns), corruption at every byte, fail-safe default, commit failure semantics, sequence/generation
  overflow, tie handling, boot-transition table (N = 1..12), concurrent commits with torn-state detection.
* AddressSanitizer build of the whole suite; zero warnings at `/W4 /WX`; `cl /kernel` compile; import check;
  `/analyze`; no-recursion/no-float/no-VLA scan; three toolset versions (section 15).
* A 2 TiB volume end to end with a synthetic base (nothing proportional to the volume allocated up front,
  scattered redirection, whole-volume discard in milliseconds).

### 14.2 NOT validated, needs the driver and a disposable VM lab

* Anything involving a real storage stack: IRP/SRB handling, filter attach and detach, boot-start loading,
  volume mount ordering, paging I/O, the pagefile on a protected volume, hibernation and crash-dump paths,
  Fast Startup, BitLocker (above or below the filter), multiple volumes, Storport miniport interaction.
* IRQL behaviour, push locks versus spin locks, `ExAllocatePool2` under real memory pressure, Driver Verifier,
  Static Driver Verifier, Code Analysis for drivers, HLK.
* Behaviour of NTFS and other filesystems when writes start failing (volume dirty, hard errors, bugchecks on
  failed paging writes) once the overlay is exhausted.
* Real device characteristics: write cache and flush barriers, sector atomicity assumptions behind the
  control-block layout, 4Kn devices, SSD TRIM interactions.
* Interception of every write-capable path (TRIM, WRITE SAME, ODX, SCSI/ATA pass-through, `\\.\PhysicalDrive`
  writes). The engine protects what is routed to it.
* Signing, Secure Boot, installation and servicing.
* Performance: the benchmark is a user-mode simulation (section 16), not driver performance.
* Compilers and architectures other than MSVC x64 (the GCC/Clang atomics branch was never built here).

---

## 15. Build, test and results

### 15.1 How to run

From PowerShell or cmd, in `freeze\storage-engine`:

```
.\build.cmd                         full run: build, /kernel check, import check, scan, release tests, ASan tests, quick benchmark
.\build.cmd clean quick analyze     clean rebuild, short benchmark, MSVC /analyze
.\build.cmd noasan nobench          fast edit-compile-test loop
set DMSFZ_VSROOT=C:\Program Files\Microsoft Visual Studio\2022\Community & .\build.cmd     (pick a toolset)
set DMSFZ_TEST_ARGS=--seed 0x1234 --repeat 10 --long & .\build.cmd noasan nobench           (pass test arguments)
```

(From Git Bash use `cmd.exe //c ".\build.cmd"`. A bare `cmd /c build.cmd` fails on hosts that set
`NoDefaultCurrentDirectoryInExePath`, which the development host does.) Outputs go to `build\release`
(`dmsfz.lib`, `dmsfz_tests.exe`, `dmsfz_bench.exe`), `build\asan`, `build\kernel` (the `/kernel` objects).
`build.cmd` selects the toolchain with `vswhere -latest` unless `DMSFZ_VSROOT` is set, builds everything with
`/std:c17 /W4 /WX`, and returns non-zero on any failure.

Test runner: `dmsfz_tests.exe [--seed N] [--repeat N] [--filter TEXT] [--list] [--long] [--verbose] [--tmpdir DIR]`.
The master seed is printed on every run (`--seed` reproduces it); each randomised test derives its sub-seeds
from it and fuzz runs print theirs. File-backed tests use a private directory
`%TEMP%\dmsfz-selftest-<pid>\`; files are opened delete-on-close (they vanish even if the process dies) and the
directory is removed at exit. No test or benchmark opens a raw disk or volume, uses `DeviceIoControl` on a
device, creates a VHD, or needs elevation.

### 15.2 Test inventory (65 tests)

| Group | Tests | What they establish |
|---|---|---|
| Building blocks (12) | `crc32c_vectors`, `sha256_selfcheck`, `status_strings`, `overlay_header_vector_and_roundtrip`, `overlay_header_bitflip_detection`, `shim_lock_order_checker`, `bm_basic`, `bm_2tib_sparse`, `bm_alloc_failure`, `slots_basic`, `slots_alloc_failure`, `engine_config_validation` | CRC32C against RFC 3720; on-disk vectors; every single-bit corruption detected; the lock-order and allocation checkers of the shim themselves work; block map and slot allocator incl. a 2 TiB map, allocation failure at every node, 28 invalid configurations plus NULL arguments |
| Engine (14) | `engine_read_through`, `engine_write_redirect`, `engine_partial_block_rmw`, `engine_multi_block_span`, `engine_misaligned_rejected`, `engine_eov_edges`, `engine_discard_semantics`, `engine_discard_noop_flag`, `engine_flush`, `engine_short_last_block`, `engine_stats_and_coalescing`, `engine_latency_hooks`, `engine_zero_length_and_null`, `engine_2tib_sparse_volume` | read-through, write-redirect, partial RMW, multi-block span, misaligned, end-of-volume, discard and flush each run over the 8-way matrix sector {512, 4096} x block {4K, 64K} x overlay {RAM, file-like}; exact counters and request coalescing; a real engine on a 2 TiB volume |
| Invariants (5) | `invariant_baseline_untouched`, `restore_discards_overlay_ram`, `restore_discards_overlay_file`, `overlay_header_classification`, `overlay_header_every_byte_corruption` | baseline hash after heavy workloads incl. exhaustion (read-only pages / read-only handle as base); new generation reads baseline; 3 consecutive restarts; 18 header scenarios; every byte of the header corrupted two ways |
| Randomised model tests (4) | `fuzz_ram_overlay`, `fuzz_file_like_overlay`, `fuzz_real_files`, `fuzz_limited_overlay` | 19 configurations x 3 seeds (57 runs, 2,000-3,000 operations each: reads, writes, single-sector writes, block writes, discards, flushes, invalid requests, full verification); block sizes 512 B to 1 MiB, stripes 1 to 64, RAM / file-like / real-file overlays, memory and real-file bases, limited overlays with exact `OVERLAY_FULL` prediction |
| Concurrency (3) | `mt_sector_tags_ram`, `mt_sector_tags_file`, `mt_uniform_blocks_with_discards` | 8 writers sharing every block + 4 readers (lost updates, torn sectors, time going backwards); whole-block and pair writers + racing discarders + readers (torn reads, map/data/accounting agreement); 64/32/16/8/4/2/1 stripes; deadlock watchdog |
| Exhaustion (7) | `exhaustion_full_cycle`, `exhaustion_events_step_through_levels`, `exhaustion_overlay_larger_than_volume`, `exhaustion_default_thresholds`, `exhaustion_backend_out_of_space`, `exhaustion_partial_request`, `exhaustion_concurrent_fill` | fill to the limit, `OVERLAY_FULL` for every write kind, base never read or written while refusing, reads and discards work, recovery by discard, thresholds in order (also when one request crosses several), physical out-of-space, 8 writers racing to exhaustion |
| Fault injection (8) | `fault_alloc_every_nth`, `fault_alloc_at_every_position`, `fault_create_every_allocation`, `fault_overlay_write_errors`, `fault_base_read_errors`, `fault_overlay_read_errors`, `fault_flush_error`, `fault_disk_overlay_create` | every-Nth (12 periods) and every-single allocation failure; failure of every allocation during creation; overlay write failure at every position, clean / torn / garbled; base read failure at every position and periodic; leak and size-mismatch checks after each |
| Control block (12) | `ctl_record_vector_and_validation`, `ctl_basic_commit_and_ab_alternation`, `ctl_torn_write_every_offset`, `ctl_corruption_every_offset`, `ctl_both_invalid_fails_safe`, `ctl_commit_failure_semantics`, `ctl_equal_sequence_tie_prefers_frozen`, `ctl_open_io_errors`, `ctl_allocation_failures`, `ctl_boot_transition_table`, `ctl_boot_sequence_on_medium`, `ctl_concurrent_commits` | the power-loss simulation (61,455 torn-write cases), corruption at every byte, fail-safe default, boot countdown N = 1..12 |

### 15.3 Results on the development host

The toolset table, the seeds, the test counts and the benchmark are generated from the saved logs of the runs (no number there is typed by hand); the mutation summary is written from the output of the mutation run.

| Toolset | `cl` | Warnings (/W4 /WX) | `/kernel` compile | Import check | `/analyze` | Static scan | Release tests | ASan tests | Overall |
|---|---|---|---|---|---|---|---|---|---|
| Visual Studio 2022 Community, MSVC 14.44 | 19.44.35230 | 0 | OK | OK | no findings | clean | 65/65 in 50.73 s | 65/65 in 305.39 s | PASS |
| Visual Studio Build Tools 2019, MSVC 14.29 | 19.29.30159 | 0 | OK | OK | no findings | clean | 65/65 in 66.87 s | 65/65 in 295.29 s | PASS |
| Visual Studio Build Tools 2026, MSVC 14.52 (default: `vswhere -latest`) | 19.52.37029 | 0 | OK | OK | no findings | clean | 65/65 in 50.42 s | 65/65 in 292.85 s | PASS |

Seeds used by the runs in the table (each run is reproducible with `--seed`):

* Visual Studio 2022 Community: release run seed `0xabcf81b515a09815`, ASan run seed `0x2e81a706315d2d8f`
* Visual Studio Build Tools 2019: release run seed `0x1d7a79ce96b37bc9`, ASan run seed `0xda71bd6225304494`
* Visual Studio Build Tools 2026: release run seed `0xdc352a10809cc7c1`, ASan run seed `0xd08af58103c2e924`

* **Last complete run on the final sources** (`build.cmd clean quick analyze`, default toolset, after the final source change): release **65/65 passed** (seed `0x1a8158d28cf82e35`, 258.97 s), ASan **65/65 passed** (seed `0x7b7ccde09335f662`, 637.10 s), `/kernel`, import check, scan and `/analyze` clean, benchmark baseline CRC32C 0xF6717432 -> 0xF6717432 (unchanged); exit code 0, 999 s wall. The test phases ran about 5x slower than in the table because the host was busy with other work during this run (30 to 67% CPU used by other processes in a spot check).
* **Repeated default runs**: `dmsfz_tests.exe --repeat 10 --seed 0x5EED0001` ran the whole suite 10 times with different derived master seeds: **650 passed, 0 failed** (650 test executions) in 603.31 s.
  Master seeds: `0x03317bb4875fb038`, `0xdc1fe0f7d1dc60cc`, `0x753b132de64bc477`, `0x2e63f48cf0091f85`, `0x50874239b8d4ed79`, `0x97d4f2fb7077de5a`, `0x8df23d4e6ed8c109`, `0xe2e1141070b0fc45`, `0x40931c0f0124dff6`, `0xa8286f2d21acde01`
* **Long mode**: `dmsfz_tests.exe --long --seed 0x5EED1000` (8 seeds per fuzz configuration, 3x the operations, bigger stress runs): **65 passed, 0 failed** in 817.75 s (master seed `0x000000005eed1000`).

* **AddressSanitizer** (`/fsanitize=address`, debug CRT): the whole suite ran under it with zero reports on every
  toolset in the table.
* **Kernel-compatibility build check**: `cl /kernel /W4 /WX /c` over all 8 core sources succeeds on all three
  toolsets with zero warnings. The import check links those objects with `/NODEFAULTLIB`; the only unresolved
  symbols are `memset`, `memcmp`, `memcpy`, `__security_cookie`, `__security_check_cookie`,
  `__GSHandlerCheck` (compiler intrinsics and `/GS` support, both supplied in a WDK build).
* **Static scan** (`tools/scan_core.py`): 111 functions, 191 call edges, no recursion, no `float`/`double`, no
  CRT heap, stdio, `errno`, `alloca`, `setjmp`, hosted headers or VLAs.
* **Mutation check** (a check of the tests, performed once during development with throwaway scripts that are NOT
  part of the repository, so it is described here but cannot be repeated from the tree): 26 distinct bugs were
  injected one at a time into a scratch copy of the engine, built and run against the full suite.
  The original suite killed 25 of 26; the survivor (level events delivered as a jump instead of one step per
  level, only observable when a single request crosses several thresholds) exposed a real gap, which
  `exhaustion_events_step_through_levels` now closes, and all 26 are killed. Examples of what each
  class is caught by:

| Injected bug | Caught by |
|---|---|
| stripe locks neither taken nor released | `mt_sector_tags_ram`, `mt_sector_tags_file`, `mt_uniform_blocks_with_discards` |
| stripe locks taken in descending order | deadlock watchdog in the multithreaded tests (the hang is turned into a failure) |
| mapping published before the data write | `fault_overlay_write_errors`, `fault_alloc_every_nth`, `exhaustion_backend_out_of_space` |
| RMW skips the head or tail copy from the base | `engine_partial_block_rmw`, `engine_multi_block_span`, both `mt_sector_tags_*`, 4 fault tests |
| discard unmaps but does not free the slot | `engine_stats_and_coalescing`, `mt_uniform_blocks_with_discards`, `exhaustion_full_cycle` |
| reserved slots not returned after a failed write | `fault_alloc_at_every_position` (and others) |
| no fail-stop when exhausted | `exhaustion_full_cycle`, `exhaustion_backend_out_of_space` |
| a refused write still reads the base | `exhaustion_full_cycle` |
| a failed base read during RMW is ignored | `fault_base_read_errors` |
| physical out-of-space does not lower capacity | `exhaustion_backend_out_of_space` |
| flush not forwarded to the overlay | `engine_flush`, `fault_flush_error` |
| final short block not clipped | `engine_partial_block_rmw`, `engine_eov_edges`, `engine_discard_semantics`, `engine_short_last_block` |
| non-contiguous slots coalesced into one read | both `mt_sector_tags_*`, `mt_uniform_blocks_with_discards`, fault tests |
| level events jump instead of stepping | `exhaustion_events_step_through_levels` (added after this mutant survived) |
| control commit overwrites the active slot | `ctl_torn_write_every_offset`, `ctl_corruption_every_offset`, `ctl_basic_commit_and_ab_alternation` |
| control commit does not flush | `ctl_basic_commit_and_ab_alternation`, `ctl_commit_failure_semantics` |
| control CRC does not cover its last bytes | 10 control-block tests |
| fail-safe default is THAWED | `ctl_both_invalid_fails_safe`, `ctl_corruption_every_offset` |
| equal-sequence tie ignores FROZEN | `ctl_equal_sequence_tie_prefers_frozen` |
| thaw-for-N counts one boot too few | `ctl_boot_transition_table`, `ctl_boot_sequence_on_medium` |
| overlay header CRC not checked | the three `overlay_header_*` tests |
| stale overlay data not released | `restore_discards_overlay_file`, `overlay_header_classification` |
| stripe/overlay objects leak on destroy | every test that tears an engine down |

---

## 16. Benchmark (USER-MODE SIMULATION, NOT DRIVER PERFORMANCE)

`bench\bench_main.c` (built by `build.cmd`, run with `--quick` there; full run: `build\release\dmsfz_bench.exe`).
It measures the engine running in an ordinary process on ordinary files (Win32 `ReadFile`/`WriteFile` through the
OS file cache) and on memory, next to direct access to the same base image file. There is no storage stack, no
IRP, no paging I/O and no kernel locking in this measurement; a real driver adds per-request completion paths,
works against a physical device rather than the OS cache, and will be slower per request. Use the table to compare
the engine with the primitives it sits on, and to see the engine's own per-request cost, not as a performance
claim for the driver.

Method: each row is one pass over a 256 MiB image (65,536 requests of 4 KiB or 4,096 of 64 KiB); latency is
measured around each call with `QueryPerformanceCounter`, throughput over the whole pass; the OS file cache is
warm; the engine's base is the image behind a **read-only** handle, so the engine cannot write it (the
benchmark verifies the image CRC32C is unchanged before the direct-write rows modify the scratch image). Engine
sections write every block once ("new blocks"), write them again ("rewrite"), then read them back ("overlay
hit"), each on a fresh engine. In section D the 4 KiB rows touch 16 slots per 64 KiB block, so one write in 16 is
the copy-up of a block and the other 15 are in place.

Full run on the development host (Intel Core i5-10400 @ 2.90 GHz, 6 cores / 12 threads, 31.9 GiB RAM, Windows 10
Pro build 19045, SSDs (Crucial BX500, 2 x Samsung 870 EVO); MSVC 19.52 `/O2 /MT`). The host is an everyday
workstation with its usual background software (including any real-time antivirus) running; no heavy job other
than the benchmark was started during the run, but no attempt was made to isolate the machine, so read
differences of a few percent as noise:

```
DMS Freeze storage engine benchmark -- USER-MODE SIMULATION, NOT DRIVER PERFORMANCE
Machine: Intel(R) Core(TM) i5-10400 CPU @ 2.90GHz
         12 logical processors, 31.9 GiB RAM, Windows 10.0 build 19045
Compiler: MSVC 195237029 (_MSC_FULL_VER), /O2 /MT, C17
Image: 256 MiB ordinary file in C:\Users\CIU\AppData\Local\Temp\dmsfz-bench-43432 (OS file cache warm; AV/EDR real-time scanning, if any, is active)
Each row is one pass over the 256 MiB image (4K rows: 65536 requests, 64K rows: 4096 requests).
Latency is measured per request around the call; throughput over the whole pass.

A. Reads (base = the image through a READ-ONLY handle)
  workload                                   target                          ops      MiB/s       IOPS    avg us   p50 us   p99 us    max us
  ------------------------------------------ -------------------------- -------- ---------- ---------- --------- -------- -------- ---------
  seq read 4K                                direct file read (the image)    65536     1456.0     372744      2.65     2.40     4.30     108.8
  rand read 4K                               direct file read (the image)    65536      887.3     227152      4.38     3.40    14.40     134.7
  seq read 64K                               direct file read (the image)     4096     5176.4      82822     12.05     9.90    42.90     101.2
  rand read 64K                              direct file read (the image)     4096     4627.1      74034     13.48    10.70    41.90      77.1
  seq read 4K (nothing redirected)           engine, read-through to base    65536     1426.2     365095      2.71     2.50     3.90     103.2
  rand read 4K (nothing redirected)          engine, read-through to base    65536      858.0     219645      4.53     3.50    14.70     118.8
  seq read 64K (nothing redirected)          engine, read-through to base     4096     4699.6      75193     13.27    10.90    45.40     152.1
  rand read 64K (nothing redirected)         engine, read-through to base     4096     4326.2      69219     14.42    11.30    45.70      97.9

B. Engine, RAM overlay, 4 KiB blocks: write new blocks -> rewrite -> read overlay hits
  workload                                   target                          ops      MiB/s       IOPS    avg us   p50 us   p99 us    max us
  ------------------------------------------ -------------------------- -------- ---------- ---------- --------- -------- -------- ---------
  seq write 4K (new blocks)                  engine + RAM overlay          65536     4642.9    1188588      0.82     0.20     0.50     395.1
  seq write 4K (rewrite)                     engine + RAM overlay          65536     9678.0    2477563      0.38     0.30     0.90      88.3
  seq read 4K (overlay hit)                  engine + RAM overlay          65536    10910.5    2793092      0.33     0.30     0.70      15.6
  rand write 4K (new blocks)                 engine + RAM overlay          65536     4410.6    1129117      0.86     0.20     0.60     595.0
  rand write 4K (rewrite)                    engine + RAM overlay          65536     8786.9    2249445      0.42     0.40     1.00      92.5
  rand read 4K (overlay hit)                 engine + RAM overlay          65536     6943.1    1777431      0.53     0.50     1.10      37.3
  seq write 64K (new blocks)                 engine + RAM overlay           4096     4720.6      75530     13.21     2.20   203.80     347.9
  seq write 64K (rewrite)                    engine + RAM overlay           4096    13110.3     209765      4.74     4.40    10.70      69.9
  seq read 64K (overlay hit)                 engine + RAM overlay           4096    12159.4     194550      5.11     4.80     9.50      73.2
  rand write 64K (new blocks)                engine + RAM overlay           4096     3658.1      58530     17.05     2.40   272.80     549.7
  rand write 64K (rewrite)                   engine + RAM overlay           4096    13923.9     222782      4.45     4.20     7.90     163.2
  rand read 64K (overlay hit)                engine + RAM overlay           4096    10509.6     168153      5.92     5.40    12.00     128.1
  rand write 512B (RMW copy-up)              engine + RAM overlay          65536       56.8     116364      8.55     6.00    28.30    1791.4
  rand write 512B (in place)                 engine + RAM overlay          65536     2530.2    5181817      0.16     0.10     0.50      78.2

C. Engine, file overlay (ordinary file slot store), 4 KiB blocks
  workload                                   target                          ops      MiB/s       IOPS    avg us   p50 us   p99 us    max us
  ------------------------------------------ -------------------------- -------- ---------- ---------- --------- -------- -------- ---------
  seq write 4K (new blocks)                  engine + file overlay         65536      521.1     133402      7.47     4.10    52.60    1073.1
  seq write 4K (rewrite)                     engine + file overlay         65536      951.5     243588      4.08     3.80     6.50     259.3
  seq read 4K (overlay hit)                  engine + file overlay         65536     1430.6     366234      2.70     2.50     3.90      99.0
  rand write 4K (new blocks)                 engine + file overlay         65536      689.5     176505      5.63     4.20    27.50     237.1
  rand write 4K (rewrite)                    engine + file overlay         65536      959.8     245711      4.04     3.90     5.60      69.9
  rand read 4K (overlay hit)                 engine + file overlay         65536      827.2     211756      4.69     3.60    15.30     235.8
  seq write 64K (new blocks)                 engine + file overlay          4096     1655.9      26495     37.71    34.50    76.10    8549.1
  seq write 64K (rewrite)                    engine + file overlay          4096     3372.3      53957     18.50    15.30    59.30     200.7
  seq read 64K (overlay hit)                 engine + file overlay          4096     4583.6      73337     13.61    11.00    48.80     117.6
  rand write 64K (new blocks)                engine + file overlay          4096     1829.6      29274     34.12    34.20    61.40     141.8
  rand write 64K (rewrite)                   engine + file overlay          4096     3582.9      57327     17.41    14.90    51.40     114.6
  rand read 64K (overlay hit)                engine + file overlay          4096     4387.9      70206     14.21    11.30    41.30      64.7
  rand write 512B (RMW copy-up)              engine + file overlay         65536       38.8      79521     12.53    10.20    37.30    3216.1
  rand write 512B (in place)                 engine + file overlay         65536       93.0     190464      5.21     3.70    11.30   18193.1

D. Engine, RAM overlay, 64 KiB blocks (note the cost of sub-block writes)
  workload                                   target                          ops      MiB/s       IOPS    avg us   p50 us   p99 us    max us
  ------------------------------------------ -------------------------- -------- ---------- ---------- --------- -------- -------- ---------
  rand write 4K (first pass, incl. copy-up)  engine + RAM ovl, 64K blocks    65536     1402.5     359038      2.76     0.40    40.50     582.5
  rand write 4K (second pass)                engine + RAM ovl, 64K blocks    65536     8233.8    2107863      0.45     0.40     1.00      56.0
  rand read 4K (overlay hit)                 engine + RAM ovl, 64K blocks    65536     7840.9    2007271      0.47     0.40     0.90     115.6
  seq write 64K (new blocks)                 engine + RAM ovl, 64K blocks     4096     5362.2      85795     11.63     1.70   173.10     291.3
  seq write 64K (rewrite)                    engine + RAM ovl, 64K blocks     4096    14729.1     235665      4.21     4.00     8.70      18.8
  seq read 64K (overlay hit)                 engine + RAM ovl, 64K blocks     4096    12276.2     196419      5.06     4.80     8.50      58.5
  rand write 64K (new blocks)                engine + RAM ovl, 64K blocks     4096     4519.4      72310     13.79     1.80   217.90     388.4
  rand write 64K (rewrite)                   engine + RAM ovl, 64K blocks     4096    15169.5     242712      4.08     3.90     7.40     126.0
  rand read 64K (overlay hit)                engine + RAM ovl, 64K blocks     4096    12019.3     192309      5.17     5.00     7.90      44.7

Baseline image CRC32C before engine runs: 0x4586D400, after: 0x4586D400 -> UNCHANGED (as required)

E. Direct writes to the image (for comparison; modifies the scratch image, run last)
  workload                                   target                          ops      MiB/s       IOPS    avg us   p50 us   p99 us    max us
  ------------------------------------------ -------------------------- -------- ---------- ---------- --------- -------- -------- ---------
  seq write 4K                               direct file write (the image)    65536      981.9     251358      3.95     3.70     6.00     218.4
  rand write 4K                              direct file write (the image)    65536      699.3     179025      5.56     4.60    15.90     153.0
  seq write 64K                              direct file write (the image)     4096     3737.0      59792     16.70    14.40    49.90     197.9
  rand write 64K                             direct file write (the image)     4096     3500.1      56002     17.83    15.00    48.50     277.9
  rand write 512B                            direct file write (the image)    65536       93.4     191307      5.19     4.30    14.80     104.2

Thread scaling: random 4096-byte requests, 64 MiB memory base, RAM overlay, all blocks already
redirected (isolates engine locking, atomics and copy bandwidth from file-system costs)
  workload                threads  total ops/s   per-thread   speed-up
  ---------------------- -------- ------------ ------------ ----------
  random read (hit)             1      2954522      2954522      1.00x
  random read (hit)             2      4668954      2334477      1.58x
  random read (hit)             4      6350005      1587501      2.15x
  random read (hit)             8      7261963       907745      2.46x
  random write (rewrite)        1      2661835      2661835      1.00x
  random write (rewrite)        2      3423957      1711978      1.29x
  random write (rewrite)        4      3560402       890100      1.34x
  random write (rewrite)        8      3620803       452600      1.36x

Thread scaling: random 512-byte requests, 4 MiB memory base, RAM overlay, all blocks already
redirected (isolates engine locking, atomics and copy bandwidth from file-system costs)
  workload                threads  total ops/s   per-thread   speed-up
  ---------------------- -------- ------------ ------------ ----------
  random read (hit)             1     12648901     12648901      1.00x
  random read (hit)             2     11477004      5738502      0.91x
  random read (hit)             4     13120196      3280049      1.04x
  random read (hit)             8     15695107      1961888      1.24x
  random write (rewrite)        1     10529225     10529225      1.00x
  random write (rewrite)        2      9637834      4818917      0.92x
  random write (rewrite)        4     11022373      2755593      1.05x
  random write (rewrite)        8     12146499      1518312      1.15x

Notes: user-mode simulation. Rows compare ReadFile/WriteFile through the OS file cache with the
engine running on the same primitives; memory-only rows isolate engine CPU cost. Do not read these
numbers as driver performance: the driver runs in a storage stack with IRP/paging overheads, on a
physical device, with kernel locks and per-request completion paths.
```

What the table says (all numbers from the run above):

* **Read-through** (nothing redirected) is within noise of direct file reads: 1,426 vs 1,456 MiB/s (sequential
  4K), 858 vs 887 (random 4K), 4,700 vs 5,176 (sequential 64K), 4,326 vs 4,627 (random 64K); medians differ by
  0.1 us at 4 KiB and 0.6 to 1.0 us at 64 KiB. Across two full runs the sign of the difference changed for
  some rows, so treat anything under about 10% as noise. The engine adds a map lookup and a lock
  pair per block to a file read that costs several microseconds.
* **File overlay**: writing new 4 KiB blocks costs about what a direct file write costs (median 4.1 us sequential
  and 4.2 us random, against 3.7 and 4.6 us for direct writes), rewrites of redirected blocks 3.8 to 3.9 us, and
  reads of redirected blocks equal direct reads (2.5 vs 2.4 us sequential, 3.6 vs 3.4 us random). All of it is
  dominated by the `ReadFile`/`WriteFile` call. New 64 KiB blocks cost more (median 34 us vs 15 us for a direct
  write) because they extend the overlay file; the rewrite (15 us) equals a direct write.
* **RAM overlay**: median 0.2 us for a new 4 KiB block, 0.3 to 0.5 us for a rewrite or a read; 64 KiB rewrites and
  reads run at about 12 to 15 GB/s (memory-copy bound). The 64 KiB new-block averages (13 to 17 us) are
  first-touch allocation of 1 MiB chunks (p99 200 to 270 us); their medians are 2.2 to 2.4 us.
* **Sub-block writes**: a 512-byte write into an unmapped 4 KiB block (copy-up: two base reads and an overlay
  write) costs 6.0 us median on the RAM overlay and 10.2 us on the file overlay, against 0.1 us and 3.7 us once
  the block is redirected. With 64 KiB blocks a 4 KiB write into an unmapped block copies 60 KiB up from the
  base (section D: average 2.8 us against a 0.4 us median; one write in 16 is a copy-up). Block size is a
  trade-off between map memory (smaller is costlier) and copy-up cost (larger is costlier); 4 KiB is the
  default for that reason.
* **Thread scaling.** With 4 KiB requests over a 64 MiB set the engine is copy-bandwidth bound: reads reach
  7.3 M requests/s at 8 threads (about 30 GB/s of copies, 2.5x the single thread) and rewrites 3.6 M/s (1.4x),
  and removing the statistics changes nothing (second table: 2.4x and 1.3x). With 512-byte requests the
  throughput is stuck at 10 to 16 M requests/s whatever the thread count (reads 1.24x, rewrites 1.15x at 8
  threads), and building the same benchmark from the same sources with `-DDMSFZ_NO_STATS` (statistics compiled
  out) gives 56 M reads/s and 48 M writes/s at 8 threads (3.0x and 3.3x). So **the shared statistics counters
  are the scaling limit for small requests**; they cost about 25 ns per request even single-threaded. The
  stripe locks are not the limit. The kernel port should shard the counters per processor (an optional shim
  callback returning a processor hint is enough).

Same benchmark, statistics compiled out (`cl /DDMSFZ_NO_STATS ... src\*.c bench\bench_main.c`), thread-scaling
sections only:

```
Thread scaling: random 4096-byte requests, 64 MiB memory base, RAM overlay, all blocks already
redirected (isolates engine locking, atomics and copy bandwidth from file-system costs)
  workload                threads  total ops/s   per-thread   speed-up
  ---------------------- -------- ------------ ------------ ----------
  random read (hit)             1      3055810      3055810      1.00x
  random read (hit)             2      5072836      2536418      1.66x
  random read (hit)             4      6903205      1725801      2.26x
  random read (hit)             8      7247004       905875      2.37x
  random write (rewrite)        1      2744906      2744906      1.00x
  random write (rewrite)        2      3606515      1803257      1.31x
  random write (rewrite)        4      3685729       921432      1.34x
  random write (rewrite)        8      3572648       446581      1.30x

Thread scaling: random 512-byte requests, 4 MiB memory base, RAM overlay, all blocks already
redirected (isolates engine locking, atomics and copy bandwidth from file-system costs)
  workload                threads  total ops/s   per-thread   speed-up
  ---------------------- -------- ------------ ------------ ----------
  random read (hit)             1     18626310     18626310      1.00x
  random read (hit)             2     25521435     12760717      1.37x
  random read (hit)             4     39060211      9765053      2.10x
  random read (hit)             8     55977133      6997142      3.01x
  random write (rewrite)        1     14424343     14424343      1.00x
  random write (rewrite)        2     23382651     11691326      1.62x
  random write (rewrite)        4     35254871      8813718      2.44x
  random write (rewrite)        8     47775455      5971932      3.31x
```

---

## 17. Known limitations

1. **No shrinking within a session.** Discard frees slots for reuse but RAM chunks, map nodes and the
   overlay file keep their size until the engine is destroyed (the file is truncated at the next session).
2. **Slot numbers are 32-bit**: at most 2^32 - 2 blocks of overlay per engine (16 TiB at 4 KiB, 2 TiB at
   512-byte blocks). The RAM backend is limited to 2^24 chunks.
3. **Failed in-place overwrite**: if a backend write fails part way through an already redirected block,
   some sectors of that block may hold new data and some old (like a failed disk write). New blocks are never
   affected (unpublished).
4. **A request is not atomic as a whole**; a request spanning several lock windows can fail between windows,
   leaving earlier windows applied. A failure inside a window never leaves a new block half published.
5. **Physical out-of-space is handled conservatively**: the capacity drops to the start of the failed run;
   the engine does not retry with a smaller run.
6. **Overlay data is not scrubbed or encrypted by the engine.** After truncation the old overlay bytes stay in
   free space of the overlay volume. Put the overlay on an encrypted volume (or below BitLocker, where it is
   ciphertext) if that matters.
7. **No asynchronous I/O**: all callbacks are synchronous, so concurrency is bounded by the number of driver
   worker threads, and a driver port cannot simply forward IRPs.
8. **Shared statistics counters** are a few locked adds on shared cache lines per request. Measured (section 16):
   they cost about 25 ns per request and cap small-request throughput at roughly 10 to 16 M requests/s
   regardless of thread count (3.0x to 3.3x scaling at 8 threads without them). A kernel port should shard
   them per processor; `-DDMSFZ_NO_STATS` compiles them out for experiments.
9. **The control block cannot tell "newest slot unreadable" from "newest write never happened"**: if the
   newest slot becomes unreadable the previous committed state is used (tested and documented). After such a
   media fault the DMS service must re-verify and re-apply the requested mode once it is running.
10. **One writer** for the control block (section 10.2).
11. **No audit-only / pass-through mode** exists in the engine; those are driver-level decisions made from
    the control block.
12. Block size at most 1 MiB; volume at most 4 EiB; stripes at most 64.
13. Only MSVC x64 is verified; ARM64 and the GCC/Clang atomics branch are unbuilt.
14. The CMake file is not validated (CMake is not installed on the development host).

---

## 18. Open design questions and risks for the kernel port

1. **Where does the overlay live, and how is recursion avoided?** A file on the protected volume would loop
   (writes to the overlay file are redirected into the overlay). Options: a raw reserved partition/extent
   addressed with IRPs to the lower device (cleanest, no file system in the I/O path, but needs partitioning
   at install), or a file on a separate unprotected volume (needs a second volume). Either decision defines
   the `dmsfz_file_ops` implementation and the install story.
2. **Where does the control block live?** It must be outside every protected range and reachable early at
   boot (boot-start driver), written only by the driver. A reserved sector range of the disk is the
   natural choice; it must be excluded from the protected volume's address space and from partitioning
   tools.
3. **Filter placement.** A volume-level filter misses writes that go to the disk directly
   (`\\.\PhysicalDriveN`, pass-through); a disk-level filter sees all of them but then sees the partition
   offsets, and sits below or above BitLocker depending on placement (plaintext versus ciphertext overlay).
4. **Complete interception inventory** (TRIM/UNMAP, WRITE SAME, ODX copy offload, FORMAT, pass-through, ATA
   security erase, `IOCTL_DISK_*` that change layout) and the read-side bypasses (BypassIO veto). Any path that reaches the physical medium and is not
   routed through the engine breaks I1 at system level.
5. **Synchronous callbacks under paging pressure**: confirm no deadlock when the overlay medium needs memory
   that can only be freed by paging that is blocked on the same volume. Consider pre-reserved I/O contexts
   and a dedicated worker pool.
6. **What does NTFS do when the overlay is exhausted?** Failed paging or metadata writes can produce
   bugchecks (`KERNEL_DATA_INPAGE_ERROR`, `NTFS_FILE_SYSTEM`). The warning/critical thresholds are the
   mitigation (alert and restart before exhaustion); the VM lab must measure the behaviour. A restart
   always recovers (restoration boot).
7. **TRIM capability reporting**: report TRIM support so NTFS keeps issuing it (overlay space is reclaimed by
   discard) or report none (overlay only grows)? Both are safe for the engine.
8. **Hibernation, Fast Startup, crash dumps**: the overlay must not be involved in the dump/hibernate write
   path; the product already requires hibernation and Fast Startup to be disabled on protected devices
   (contract section 3).
9. **Memory**: nonpaged budget for the RAM overlay and for the map (up to about 8% of the overlay size for
   worst-case scattered usage, 0.1% typical); pick the production defaults (block size, limits) after
   measuring real workloads.
10. **IRQL and lock choices** (push lock vs ERESOURCE for the stripes, spin lock vs push lock for the
    allocator lock) need Driver Verifier and deadlock detection runs.
11. **Retry policy for `INSUFFICIENT_RESOURCES`**: the engine guarantees such failures leave state
    unchanged, so the driver can requeue instead of failing the IRP; the policy is the driver's.
12. **ARM64**: needs an explicit acquire/release atomics port (the header refuses to compile there).
13. **Upgrade and on-disk compatibility**: both formats carry a version field; behaviour on an unknown
    overlay version is "discard" and on an unknown control version is "fail-safe frozen"; a controlled
    migration path for the control block needs a decision before the first release.
