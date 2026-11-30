# Provider catalog and vhdx preparation (Phase A + B decisions)

Date: 2026-11-30. Scope: `freeze/src`, `freeze/tests`, `agent/` only. Nothing here was run against a real BCD store or VirtDisk; the real calls are for the lab VM.

## Phase A: provider catalog (no behaviour change)

`Providers/ProviderCatalog.cs` is the single source of provider ids, display names, `auto` order and stability.

| id | Display name | Stability | In `auto` | Optional |
|---|---|---|---|---|
| `uwf` | Microsoft UWF Provider | production | 1st | yes |
| `native` | DMS Kernel Protection Provider (wire id unchanged) | research | 2nd | yes |
| `vhdx` | DMS Native Protection Provider | experimental | never (explicit only) | no |
| `recovery` | DMS Recovery Provider | experimental | never (explicit only) | no |

Decisions:
- **Hooks are a `ProviderBehavior` record**, exposed as the default interface member `IProtectionProvider.Behavior`, whose default reads the catalog by `Id`. One member instead of four keeps the interface small; the defaults for `uwf`/`native` are exactly the values the engine hard-coded (pinned in `ProviderCatalogTests`), and a provider the catalog does not know behaves like `ProviderBehavior.Default` (nothing special). A new provider needs a catalog entry (or overrides `Behavior`), not an engine edit.
- Replaced checks: `FreezeEngine.Modes.cs` (install on mode change, prerequisite install, thaw served without the prerequisite), `FreezeEngine.Status.cs` (advisory preflight severity, write-filter side-effect probe), `ProviderSelector` (validation + error text `Use auto, uwf, native, vhdx or recovery.`), `ProtectionProbe` and `ServiceComposition` (register the two stubs), agent `WorkstationProtectionRule.Drift` (`ProviderCatalog.IsKnown`).
- **`auto`**: only providers with an `AutoOrder` are considered; the best catalog order wins, list order breaks ties; ids unknown to the catalog (test fakes) stay eligible and sort last. With `uwf` and `native` the result is identical to before for any registration order that had uwf first.
- **Stubs**: `Providers/Stub/StubProtectionProvider` for `vhdx` and `recovery`: `available=false`, new additive `ProviderReason.NotImplemented` (`not_implemented`; `ExperimentalDisabled` / `experimental_disabled` is also added for the later "implemented but gated" state), details `display_name`, `stability`, `implemented=false`; every mutating call returns `provider_unavailable`; `ReadStateAsync` is a failed read (never claims protection). Both new reasons count as "definitive unsupported" in `EffectiveStateCalculator`, so a device whose only providers are unavailable still reports `unsupported` exactly as before. Stubs are advisory (warn, not fail) in the preflight.
- Report impact: `providers[]` now has four entries (additive). `active_provider` and the order of the first two entries are unchanged.

## Phase B: preparation behind interfaces

### BCD: `Providers/Vhdx/BootConfiguration.cs`, `BcdEditBootConfigurationStore.cs`
- `IBootConfigurationStore`: `ReadAsync` (all entries, boot manager `default`/`displayorder`/`bootsequence`/`timeout`, current entry id), `CopyEntryAsync`, `DeleteEntryAsync`, `SetVhdDeviceAsync` (device + osdevice `vhd=[X:]\path`), `SetDescriptionAsync`, `SetDefaultAsync`, `SetBootSequenceAsync`, `ClearBootSequenceAsync`. Mutators return an error text (`null` = success) **after reading the value back**; a store that cannot confirm a write reports an error.
- **Choice: bcdedit.exe, not the WMI BCD provider.** The WMI provider (`root\WMI` `BcdStore`/`BcdObject`) uses numeric element types (locale-proof) but threads store/object references through every call, which PowerShell CIM cmdlets marshal badly (the working route is legacy `Invoke-WmiMethod` with a long script), and it cannot be exercised on the development host. bcdedit is the documented tool and the interface hides the choice: if the lab shows unparseable output, a WMI implementation replaces the class.
- **Locale risk and mitigation**: section titles and messages are localized; the parser ignores them (sections start at a dash line, objects are identified by `identifier`, which `/v` prints as a GUID, kind comes from the `osdevice` element and the well-known `{bootmgr}` GUID); the new identifier of `/copy` is the first GUID in whatever sentence is printed; `{current}` is resolved with `/enum {current} /v`; `/deletevalue` of a missing `bootsequence` is judged by readback, not exit code. The one assumption is that element names (`device`, `osdevice`, `description`, `default`, `displayorder`, `bootsequence`, `timeout`) are printed in English on every build; if not, `ReadAsync` throws `BootStoreException` (no recognisable entries) instead of returning an empty store. To verify on a non-English lab VM.
- Only braced GUIDs are accepted as ids (never `{current}`/`{default}` aliases); `DeleteEntryAsync` refuses `{bootmgr}`. BCD writes are not documented as atomic: the provider must keep the original entry as fallback.

### VirtDisk: `Providers/Vhdx/DifferencingDisk.cs`, `WindowsVirtualDiskService`, `VirtDiskNative`
- `IDifferencingDiskService` (implemented by `WindowsVirtualDiskService` next to `IVirtualDiskService`, which is unchanged so no existing fake breaks): `CreateDifferencing(child, parent)`, `GetParentInfo`, `GetIdentifiers`.
- `VirtDiskNative.CreateDifferencingParametersV2(parentPathPointer, explicitParentType=false)`: CREATE v2 block, `MaximumSize` 0, `ParentPath` PCWSTR at offset 48 (the service pins the string with `GCHandle` for the call); `ParentVirtualStorageType` (offset 68) zero by default, filled with VHDX + vendor id when asked (try this if the lab VM refuses the zero form). No `FULL_PHYSICAL_ALLOCATION` flag; the child is never created over an existing file.
- `VirtDiskInfoCodec`: request buffers and decoders for `GET_VIRTUAL_DISK_INFO` versions IDENTIFIER (2), PARENT_LOCATION (3, resolved flag + double-NUL list), PARENT_IDENTIFIER (4), PARENT_TIMESTAMP (5), PROVIDER_SUBTYPE (7); all tri-state (unreadable sections are `null` plus an error text).
- Tests: parser (English, German titles, CRLF), the store over a scripted bcdedit (readback, silent-ignore detection, localized copy message), encoders and decoders, the fakes `FakeBootConfigurationStore` and `FakeDifferencingDiskService` (`tests/.../Support/VhdxFakes.cs`).

## What the vhdx provider plugs into
Replace the `StubProtectionProvider(ProviderCatalog.Vhdx)` registration in `ServiceComposition.CreateEngine` and `ProtectionProbe.CreateDefault` with a `VhdxProtectionProvider(IBootConfigurationStore, IDifferencingDiskService, IVirtualDiskService, IPersistentAreaFiles, IProcessRunner, IPlatform)` that keeps `Id = "vhdx"`. Optionally override `Behavior` (the catalog entry already marks it advisory in the preflight and not auto-eligible); flipping `AutoOrder` in the catalog is the only step that makes `auto` consider it, to be done after acceptance. Mode logic (A/B children + BCD switch, or template copy) is not implemented; the coordinator sends the validated mechanism after the lab proof of concept.
