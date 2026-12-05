# DMS Freeze - Performance Benchmarks

Status: methodology and proposed targets only. **No driver benchmark exists, no UWF benchmark has been run, and no performance claim is made.**
Every result table in section 6 says "no data". Do not quote a number from this file as a measurement.

What exists today:

- A user-mode micro-benchmark of the storage-engine reference, `freeze/storage-engine/bench/bench_main.c`. It is labelled in its own header as a
  user-mode simulation that is **not driver performance**: it runs the engine over ordinary files or memory, through the operating-system file cache,
  with no storage stack, no IRPs, no paging I/O and no kernel locking. The storage-engine author reports its results in
  `STORAGE_ENGINE_DESIGN.md` section 16 (a placeholder at the time of writing). Its numbers describe code cost per request on one machine and must not be
  presented as disk performance.
- Design numbers for memory overhead from the same document (section 11): about 4.25 bytes per redirected block when dense, about 1.1 MiB of memory per
  GiB of overlay at 4 KiB blocks (0.1%), and about 8% in the scattered worst case. These are structure sizes, not measurements of a driver.

## 1. Questions the benchmarks must answer

1. What does the filter cost when it is attached but a volume is not protected, and when it is protected with an empty overlay?
2. What does a write cost with a RAM overlay, and with a disk overlay on a separate medium, compared with a write to the plain volume?
3. What does a read cost when the block is in the overlay compared with the baseline, and how does that change as the overlay fills?
4. How much non-paged memory do the block map and a RAM overlay use for real workloads, and where is the knee?
5. How long does the machine take to boot and shut down with protection, and how long until the engine reports the confirmed state?
6. What does the engine service cost at idle and under status polling, and how fast is a status read (WMI path for UWF)?
7. What does the server pay per device for the protection report, events and commands, at thousands of devices?
8. How does the UWF provider compare with the native provider on the same workloads and the same machines?

## 2. What is measured, by layer

### 2.1 Storage engine, user mode (exists; extended by the storage-engine owner)

| Metric | Source |
|---|---|
| Requests per second and latency histogram (the engine records a 40-bucket log2 nanosecond histogram per operation) | `dmsfz_latency_stats` |
| Cost of read through overlay versus base, write allocate versus rewrite, partial-block read-modify-write, discard, flush | `dmsfz_engine_stats` counters |
| Scaling with threads and lock stripes (the shared counters limit scaling; the kernel port should use per-processor counters) | benchmark harness |
| Map and backend memory per redirected block | `map_memory_bytes`, `backend_memory_bytes` |
| Overlay file versus RAM backend, 4 KiB versus 64 KiB blocks, 512 versus 4096 sectors | benchmark harness |

These runs are on the development host or a CI machine, with files in a private scratch directory. They are safe and do not touch any volume or device.

### 2.2 Native driver (future, Blocked)

Run on a Generation 2 VM and on physical hardware, with Driver Verifier **off** (it distorts timing). Repeat once with Verifier on to record its cost separately.

| Scenario | Configurations compared |
|---|---|
| Synthetic I/O: sequential read and write at large block sizes; random 4 KiB read, write and 70/30 mixed at queue depths 1 and 32 | (a) no filter, (b) filter attached and volume unprotected, (c) protected with an empty overlay, (d) protected with a half-full overlay, (e) UWF with a RAM overlay, (f) UWF with a disk overlay |
| Metadata-heavy: create, write, delete many small files | same |
| Application workloads: launch time of a browser and an office suite, a software install, a Windows Update cycle, a file-server copy | same |
| Memory: non-paged pool by pool tag, available memory, with the overlay at 10%, 50% and 90% of its limit | (c), (d) |
| Boot and shutdown: time to logon, time to `effective_state = protected`, shutdown time, with an empty and a nearly full overlay | (a), (c), (e) |
| Overlay exhaustion: behaviour as the overlay passes warning, critical and exhausted | (c), (e) |
| Maintenance cycle: duration of begin, restart, task, end, restart, verify on a reference install | managed only |

### 2.3 Engine service

| Metric | How |
|---|---|
| CPU and working set at idle and while the agent polls status every check-in | performance counters over 30 minutes |
| Status read time on the UWF provider (WMI path, and the `uwfmgr` fallback) | timed calls, cold and with the provider's cache |
| Pipe round trip for a cached status | timed calls from the client SDK |
| Report build time and size | measured on a device with many volumes and exclusions |
| For comparison: the legacy agent probe, which starts `dism.exe` and four to five `uwfmgr.exe` processes on every check-in | timed over many check-ins (`IMPLEMENTATION_STATUS.md` section 4) |

### 2.4 Server

| Metric | How |
|---|---|
| Check-in latency p50, p95, p99 with and without a `protection` object | load generator with signed requests (T-21) |
| Report ingestion rate; events inserted per second; duplicate handling | same |
| Database growth per device per day (state rows, events, commands) | extrapolated from a seeded run |
| Queue depth and job dispatch behaviour during an engine-install storm and a group mode change | same |
| Cost of status derivation and dashboard queries at 5,000 devices | timed queries |

## 3. Method

1. **Describe the machine**: CPU, RAM, storage model and firmware version, Windows edition and build, power plan, Defender state, VM or physical, hypervisor settings, Fast Startup and hibernation state.
2. **Control the noise**: no other workload, Windows Update paused except where it is the test, indexing and defragmentation known, thermal state stable, SSD in steady state (note any trim or garbage collection).
3. **Warm up**, then run each case at least five times; record all runs, report the median and the spread (minimum and maximum), never only the best.
4. **Same data**: identical test files, identical seeds, identical sequences for every configuration.
5. **Baseline first**: the unfiltered volume is configuration (a) and every ratio is relative to it, measured in the same session.
6. **Latency as a distribution**: p50, p99 and p99.9, not the mean.
7. **Tools** (to be confirmed when the lab exists): DiskSpd or fio for synthetic I/O, Windows Performance Recorder and Analyzer for boot and shutdown, performance counters and `poolmon` for memory, the engine's own statistics for its internals.
8. **Keep raw output** (CSV and tool logs) with the commit hash of the build and the artifact hashes, in the lab evidence store referenced by `TEST_PLAN.md` section 5.5.
9. **Virtual disks distort**: results from a VM are labelled VM results and are not compared with physical results without saying so.
10. **No claim without a method**: a number goes into a document only with the machine description, the configuration and a link to the raw data.

## 4. Proposed targets (not measurements)

These are starting points to be ratified or replaced after the first measurements. They exist so that a regression has something to be compared with, not because they have been achieved.

| Area | Proposed target |
|---|---|
| Attached filter, volume not protected | at most 3% lower throughput and at most 5 microseconds extra p99 latency at queue depth 1, relative to no filter |
| Protected volume, empty overlay, reads | at least 90% of the unfiltered 4 KiB random-read IOPS and large sequential-read throughput |
| Protected volume, writes to a RAM overlay | p99 write latency no worse than the unfiltered volume |
| Protected volume, writes to a disk overlay on a separate medium | p99 write latency at most 120% of the unfiltered volume |
| Non-paged memory | at most 1 MiB with an empty overlay; at most 8 bytes per redirected 4 KiB block when dense (design: about 4.25) |
| Boot | at most 2 seconds added to time to logon; the engine reports the confirmed state within 5 seconds of its own start on the reference hardware |
| Engine service | idle CPU near zero; working set at most 100 MB; cached status over the pipe in at most 5 milliseconds; a provider status read at most 250 milliseconds at p95 |
| Protection report | at most 10 KiB for a typical device |
| Server | 5,000 devices at the default 60-second check-in (about 83 requests per second) with p95 check-in latency at most 500 milliseconds; ingestion keeps the queue from growing |
| Overlay behaviour | warning and critical events delivered once each, in order; no write reaches the baseline at any level |

The last row is a correctness property, not a speed target: it is checked by the baseline-integrity method in `TEST_PLAN.md` section 5.2.

## 5. Hazards

- A user-mode simulation can run faster than a driver (no IRP, no paging) or slower (file cache); it says nothing about driver cost.
- A RAM overlay competes with applications for memory; throughput can be excellent until paging begins. Test with a realistic memory budget.
- Disk-overlay numbers depend on the overlay medium and on whether it shares a device with the baseline.
- UWF and the native filter both change what the operating system caches; compare like with like.
- The first enable of UWF changes system settings (paging files, indexing, defragmentation, fast boot), which alone changes performance. Record the settings before and after.
- Driver Verifier, debug builds, and attached debuggers are not valid for performance runs.

## 6. Results

| Layer | State |
|---|---|
| Storage engine, user mode | The harness exists; results are reported by the storage-engine owner in `STORAGE_ENGINE_DESIGN.md`. No number is copied here. |
| Native driver | **No data.** The driver is not implemented. |
| UWF provider on Windows | **No data.** No Enterprise, Education or IoT machine is available. |
| Engine service | **No data.** The service is written, but nothing was measured on a protected machine. |
| Server scale (T-21) | **No data.** |
| Boot and shutdown | **No data.** |

When data exists, add one row per run: date, build and artifact hash, machine description, configuration, metric, median, minimum, maximum, link to raw data.
