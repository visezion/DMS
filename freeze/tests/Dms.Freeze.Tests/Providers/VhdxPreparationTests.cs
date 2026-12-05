using System.Buffers.Binary;
using System.Runtime.InteropServices;
using System.Text;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Providers.Native;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>Phase B preparation for the vhdx provider: BCD store (parser, bcdedit implementation over a scripted runner, fake) and the differencing VirtDisk encoders.</summary>
public sealed class VhdxPreparationTests
{
    private const string Mgr = BcdIds.BootManager;
    private const string A = "{11111111-1111-1111-1111-111111111111}";
    private const string B = "{22222222-2222-2222-2222-222222222222}";

    // ---------- VhdReference ----------

    [Theory]
    [InlineData(@"vhd=[C:]\vhd\base.vhdx", "C:", @"\vhd\base.vhdx", null)]
    [InlineData(@"vhd=[D:]\a b\child, one.vhdx", "D:", @"\a b\child, one.vhdx", null)]
    [InlineData(@"vhd=[F:]\x\a.vhdx,locate=custom:12000002", "F:", @"\x\a.vhdx", "locate=custom:12000002")]
    [InlineData(@"VHD=[c:]\X.VHDX", "c:", @"\X.VHDX", null)]
    public void A_vhd_device_value_round_trips(string value, string drive, string path, string? options)
    {
        VhdReference? parsed = VhdReference.TryParse(value);
        Assert.NotNull(parsed);
        Assert.Equal(drive, parsed!.Drive);
        Assert.Equal(path, parsed.Path);
        Assert.Equal(options, parsed.Options);
        Assert.Equal(parsed, VhdReference.TryParse(parsed.ToBcdValue()));
    }

    [Theory]
    [InlineData("partition=C:")]
    [InlineData(@"ramdisk=[C:]\boot.wim,{guid}")]
    [InlineData("vhd=[C:]")]
    [InlineData("")]
    [InlineData(null)]
    public void A_value_that_is_not_a_vhd_device_does_not_parse(string? value) => Assert.Null(VhdReference.TryParse(value));

    [Fact]
    public void The_same_file_ignores_case_and_options()
    {
        var a = new VhdReference("C:", @"\v\Base.vhdx");
        Assert.True(a.SameFileAs(new VhdReference("c:", @"\V\base.VHDX", "locate=custom:1")));
        Assert.False(a.SameFileAs(new VhdReference("D:", @"\v\Base.vhdx")));
        Assert.False(a.SameFileAs(null));
    }

    // ---------- parser ----------

    private const string English = """

        Windows Boot Manager
        --------------------
        identifier              {9dea862c-5cdd-4e70-acc1-f32b344d4795}
        device                  partition=\Device\HarddiskVolume1
        path                    \EFI\Microsoft\Boot\bootmgfw.efi
        description             Windows Boot Manager
        locale                  en-US
        inherit                 {7ea2e1ac-2e61-4728-aaa3-896d9d0a9f0e}
        default                 {11111111-1111-1111-1111-111111111111}
        displayorder            {11111111-1111-1111-1111-111111111111}
                                {22222222-2222-2222-2222-222222222222}
        bootsequence            {22222222-2222-2222-2222-222222222222}
        toolsdisplayorder       {b2721d73-1db4-4c62-bf78-c548a880142d}
        timeout                 30

        Windows Boot Loader
        -------------------
        identifier              {11111111-1111-1111-1111-111111111111}
        device                  partition=C:
        path                    \Windows\system32\winload.efi
        description             Windows 11
        locale                  en-US
        osdevice                partition=C:
        systemroot              \Windows

        Windows Boot Loader
        -------------------
        identifier              {22222222-2222-2222-2222-222222222222}
        device                  vhd=[D:]\DMS\child A.vhdx,locate=custom:12000002
        path                    \Windows\system32\winload.efi
        description             DMS Protected (A)
        osdevice                vhd=[D:]\DMS\child A.vhdx,locate=custom:12000002
        systemroot              \Windows

        Windows Boot Loader
        -------------------
        identifier              {33333333-3333-3333-3333-333333333333}
        device                  partition=C:
        path                    \Windows\system32\winresume.efi
        description             Windows Resume Application
        filedevice              partition=C:
        """;

    // The same store on a German system: titles and the separator text are localized, element names are not.
    private static readonly string German = English
        .Replace("Windows Boot Manager\n", "Windows-Start-Manager\n")
        .Replace("Windows Boot Loader\n", "Windows-Startladeprogramm\n")
        .Replace("Windows Resume Application", "Windows-Fortsetzungsanwendung");

    [Theory]
    [MemberData(nameof(Outputs))]
    public void The_parser_reads_entries_and_the_boot_manager_in_any_locale(string output)
    {
        IReadOnlyList<BootEntry> entries = BcdEditParser.ParseEntries(output);
        Assert.Equal(4, entries.Count);
        Assert.Equal(BootEntryKind.BootManager, entries[0].Kind);
        Assert.Equal(new[] { A, B }, entries.Where(e => e.Kind == BootEntryKind.OsLoader).Select(e => e.Id).ToArray());
        Assert.Equal(BootEntryKind.Other, entries[3].Kind); // the resume application has no osdevice

        BootEntry child = entries[2];
        Assert.Equal("DMS Protected (A)", child.Description);
        Assert.Equal(@"D:", child.OsDeviceVhd!.Drive);
        Assert.Equal(@"\DMS\child A.vhdx", child.OsDeviceVhd.Path);
        Assert.Equal("locate=custom:12000002", child.DeviceVhd!.Options);
        Assert.Null(entries[1].DeviceVhd); // a physical partition is not a VHD

        BootManagerState manager = BcdEditParser.ParseManager(entries);
        Assert.Equal(A, manager.DefaultId);
        Assert.Equal(new[] { A, B }, manager.DisplayOrder.ToArray());   // continuation line included
        Assert.Equal(new[] { B }, manager.BootSequence.ToArray());
        Assert.Equal(30, manager.TimeoutSeconds);
    }

    public static IEnumerable<object[]> Outputs() => [[English], [German], [English.Replace("\n", "\r\n")]];

    [Fact]
    public void Output_with_no_sections_parses_to_nothing_and_a_copy_message_yields_its_guid()
    {
        Assert.Empty(BcdEditParser.ParseEntries("The boot configuration data store could not be opened.\r\nAccess is denied.\r\n"));
        Assert.Equal(B, BcdEditParser.FirstGuid($"Der Eintrag wurde erfolgreich nach {B} kopiert."));
        Assert.Null(BcdEditParser.FirstGuid("no identifier here"));
        Assert.True(BcdIds.IsGuid(A));
        Assert.False(BcdIds.IsGuid("{current}"));
    }

    // ---------- bcdedit store over a scripted runner ----------

    /// <summary>A tiny bcdedit: holds a store, answers the commands the implementation sends, prints what the real tool prints.</summary>
    private sealed class ScriptedBcdedit
    {
        public List<(string Id, string Description, string Device, string OsDevice)> Loaders { get; } =
            [(A, "Windows 11", "partition=C:", "partition=C:")];

        public string Default { get; set; } = A;

        public List<string> Sequence { get; } = new();

        public string Current { get; set; } = A;

        public bool SilentlyIgnoreSet { get; set; }

        public List<string> Commands { get; } = new();

        public ProcessResult Handle(ProcessRequest request)
        {
            string[] a = request.Arguments.ToArray();
            Commands.Add(string.Join(' ', a));
            switch (a[0])
            {
                case "/enum" when a[1] == "all":
                    return ProcessResult.Ok(Render(null));
                case "/enum" when a[1] == "{current}":
                    return ProcessResult.Ok(Render(Current));
                case "/set":
                    if (!SilentlyIgnoreSet)
                    {
                        int i = Loaders.FindIndex(l => l.Id == a[1]);
                        if (i < 0)
                        {
                            return new ProcessResult(1, string.Empty, "The specified entry was not found.");
                        }

                        var l = Loaders[i];
                        Loaders[i] = a[2] switch
                        {
                            "device" => (l.Id, l.Description, a[3], l.OsDevice),
                            "osdevice" => (l.Id, l.Description, l.Device, a[3]),
                            "description" => (l.Id, a[3], l.Device, l.OsDevice),
                            _ => l,
                        };
                    }

                    return ProcessResult.Ok("The operation completed successfully.");
                case "/default":
                    Default = SilentlyIgnoreSet ? Default : a[1];
                    return ProcessResult.Ok("The operation completed successfully.");
                case "/bootsequence":
                    Sequence.Clear();
                    Sequence.AddRange(a.Skip(1));
                    return ProcessResult.Ok("The operation completed successfully.");
                case "/deletevalue":
                    if (Sequence.Count == 0)
                    {
                        return new ProcessResult(1, string.Empty, "The element was not found.");
                    }

                    Sequence.Clear();
                    return ProcessResult.Ok("The operation completed successfully.");
                case "/copy":
                    var source = Loaders.First(l => l.Id == a[1]);
                    string id = "{44444444-4444-4444-4444-444444444444}";
                    Loaders.Add((id, a[3], source.Device, source.OsDevice));
                    return ProcessResult.Ok($"Der Eintrag wurde erfolgreich nach {id} kopiert.");
                case "/delete":
                    Loaders.RemoveAll(l => l.Id == a[1]);
                    return ProcessResult.Ok("The operation completed successfully.");
                default:
                    return new ProcessResult(1, string.Empty, "unknown command");
            }
        }

        private string Render(string? only)
        {
            var sb = new StringBuilder();
            if (only is null)
            {
                sb.Append("Windows Boot Manager\r\n--------------------\r\n");
                sb.Append($"identifier              {Mgr}\r\ndevice                  partition=\\Device\\HarddiskVolume1\r\n");
                sb.Append($"default                 {Default}\r\n");
                for (int i = 0; i < Loaders.Count; i++)
                {
                    sb.Append(i == 0 ? "displayorder            " : "                        ").Append(Loaders[i].Id).Append("\r\n");
                }

                for (int i = 0; i < Sequence.Count; i++)
                {
                    sb.Append(i == 0 ? "bootsequence            " : "                        ").Append(Sequence[i]).Append("\r\n");
                }

                sb.Append("timeout                 30\r\n\r\n");
            }

            foreach (var l in Loaders.Where(l => only is null || l.Id == only))
            {
                sb.Append("Windows Boot Loader\r\n-------------------\r\n");
                sb.Append($"identifier              {l.Id}\r\ndevice                  {l.Device}\r\npath                    \\Windows\\system32\\winload.efi\r\n");
                sb.Append($"description             {l.Description}\r\nosdevice                {l.OsDevice}\r\n\r\n");
            }

            return sb.ToString();
        }
    }

    private static (BcdEditBootConfigurationStore Store, ScriptedBcdedit Bcd, FakeProcessRunner Runner) NewStore()
    {
        var bcd = new ScriptedBcdedit();
        var runner = new FakeProcessRunner();
        runner.When(r => r.FileName.EndsWith("bcdedit.exe", StringComparison.OrdinalIgnoreCase), bcd.Handle);
        return (new BcdEditBootConfigurationStore(runner, new FakePlatform()), bcd, runner);
    }

    [Fact]
    public async Task The_store_reads_the_snapshot_and_the_current_entry_with_the_verbose_enum()
    {
        (BcdEditBootConfigurationStore store, ScriptedBcdedit bcd, FakeProcessRunner runner) = NewStore();
        BootStoreSnapshot snapshot = await store.ReadAsync(CancellationToken.None);

        Assert.Equal(A, snapshot.CurrentId);
        Assert.Equal(A, snapshot.Manager.DefaultId);
        Assert.Single(snapshot.OsLoaders);
        Assert.Equal(@"C:\Windows\System32\bcdedit.exe", runner.Requests[0].FileName);
        Assert.Equal(new[] { "/enum all /v", "/enum {current} /v" }, bcd.Commands.ToArray());
    }

    [Fact]
    public async Task An_unreadable_store_throws_instead_of_returning_an_empty_snapshot()
    {
        var runner = new FakeProcessRunner { Default = new ProcessResult(1, string.Empty, "Access is denied.") };
        var store = new BcdEditBootConfigurationStore(runner, new FakePlatform());
        BootStoreException ex = await Assert.ThrowsAsync<BootStoreException>(() => store.ReadAsync(CancellationToken.None));
        Assert.Contains("Access is denied", ex.Message);

        runner.Default = ProcessResult.Ok("unrecognisable text in some other language\r\n");
        await Assert.ThrowsAsync<BootStoreException>(() => store.ReadAsync(CancellationToken.None));
    }

    [Fact]
    public async Task Pointing_an_entry_at_a_vhd_sets_device_and_osdevice_and_reads_them_back()
    {
        (BcdEditBootConfigurationStore store, ScriptedBcdedit bcd, _) = NewStore();
        string? error = await store.SetVhdDeviceAsync(A, new VhdReference("D:", @"\DMS\child A.vhdx"), CancellationToken.None);

        Assert.Null(error);
        Assert.Contains(@"/set " + A + @" device vhd=[D:]\DMS\child A.vhdx", bcd.Commands);
        Assert.Contains(@"/set " + A + @" osdevice vhd=[D:]\DMS\child A.vhdx", bcd.Commands);
        BootStoreSnapshot after = await store.ReadAsync(CancellationToken.None);
        Assert.True(new VhdReference("D:", @"\DMS\child A.vhdx").SameFileAs(after.Find(A)!.OsDeviceVhd));
    }

    [Fact]
    public async Task A_write_the_store_does_not_read_back_is_an_error_never_a_success()
    {
        (BcdEditBootConfigurationStore store, ScriptedBcdedit bcd, _) = NewStore();
        bcd.Loaders.Add((B, "second", "partition=C:", "partition=C:"));
        bcd.SilentlyIgnoreSet = true;

        Assert.Contains("does not read back", await store.SetVhdDeviceAsync(B, new VhdReference("D:", @"\x.vhdx"), CancellationToken.None));
        Assert.Contains("does not read back", await store.SetDefaultAsync(B, CancellationToken.None));
        Assert.Contains("does not read back", await store.SetDescriptionAsync(B, "renamed", CancellationToken.None));
    }

    [Fact]
    public async Task Default_description_bootsequence_and_clear_are_verified_by_readback()
    {
        (BcdEditBootConfigurationStore store, ScriptedBcdedit bcd, _) = NewStore();
        bcd.Loaders.Add((B, "second", "partition=C:", "partition=C:"));

        Assert.Null(await store.SetDefaultAsync(B, CancellationToken.None));
        Assert.Equal(B, bcd.Default);
        Assert.Null(await store.SetDescriptionAsync(B, "DMS (B)", CancellationToken.None));
        Assert.Null(await store.SetBootSequenceAsync([B, A], CancellationToken.None));
        Assert.Equal(new[] { B, A }, (await store.ReadAsync(CancellationToken.None)).Manager.BootSequence.ToArray());
        Assert.Null(await store.ClearBootSequenceAsync(CancellationToken.None));
        Assert.Empty(bcd.Sequence);
        Assert.Contains($"/deletevalue {Mgr} bootsequence", bcd.Commands);

        // Clearing when there is nothing to clear: bcdedit fails, the readback says it is empty, so it is a success.
        Assert.Null(await store.ClearBootSequenceAsync(CancellationToken.None));
    }

    [Fact]
    public async Task Copy_takes_the_new_identifier_from_a_localized_message_and_delete_refuses_the_boot_manager()
    {
        (BcdEditBootConfigurationStore store, ScriptedBcdedit bcd, _) = NewStore();
        BootCopyResult copy = await store.CopyEntryAsync(A, "DMS copy", CancellationToken.None);
        Assert.True(copy.Ok);
        Assert.Equal("{44444444-4444-4444-4444-444444444444}", copy.NewId);

        Assert.Null(await store.DeleteEntryAsync(copy.NewId!, CancellationToken.None));
        Assert.DoesNotContain(bcd.Loaders, l => l.Id == copy.NewId);
        Assert.NotNull(await store.DeleteEntryAsync(Mgr, CancellationToken.None));
        Assert.NotNull(await store.DeleteEntryAsync("{current}", CancellationToken.None));
        Assert.Null(await store.DeleteEntryAsync(copy.NewId!, CancellationToken.None)); // already gone
    }

    [Fact]
    public async Task Identifiers_that_are_not_guids_never_reach_bcdedit()
    {
        (BcdEditBootConfigurationStore store, ScriptedBcdedit bcd, _) = NewStore();
        Assert.NotNull(await store.SetDefaultAsync("{default}", CancellationToken.None));
        Assert.NotNull(await store.SetVhdDeviceAsync("junk", new VhdReference("C:", @"\a.vhdx"), CancellationToken.None));
        Assert.NotNull(await store.SetBootSequenceAsync(["{current}"], CancellationToken.None));
        Assert.False((await store.CopyEntryAsync("x", "d", CancellationToken.None)).Ok);
        Assert.Empty(bcd.Commands);
    }

    // ---------- fake store contract ----------

    [Fact]
    public async Task The_fake_store_behaves_like_the_contract_and_supports_failure_injection()
    {
        var store = new FakeBootConfigurationStore();
        string a = store.AddLoader("Windows 11");
        string b = store.AddLoader("child", device: @"vhd=[D:]\DMS\a.vhdx");

        Assert.Null(await store.SetDefaultAsync(b, CancellationToken.None));
        Assert.Null(await store.SetBootSequenceAsync([a], CancellationToken.None));
        BootStoreSnapshot snapshot = await store.ReadAsync(CancellationToken.None);
        Assert.Equal(b, snapshot.Manager.DefaultId);
        Assert.Equal(new[] { a }, snapshot.Manager.BootSequence.ToArray());
        Assert.Equal(a, snapshot.CurrentId);
        Assert.Equal("D:", snapshot.Find(b)!.DeviceVhd!.Drive);

        store.FailNext = "boom";
        Assert.Equal("boom", await store.SetDefaultAsync(a, CancellationToken.None));
        Assert.Equal(b, store.DefaultId);
        Assert.NotNull(await store.SetDefaultAsync("{99999999-9999-9999-9999-999999999999}", CancellationToken.None));
        store.ReadFails = true;
        await Assert.ThrowsAsync<BootStoreException>(() => store.ReadAsync(CancellationToken.None));
    }

    // ---------- VirtDisk encoders ----------

    [Fact]
    public void The_differencing_create_block_is_version_2_with_the_parent_path_pointer_at_offset_48()
    {
        var pointer = new IntPtr(0x0000_1234_5678_9ABC);
        byte[] block = VirtDiskNative.CreateDifferencingParametersV2(pointer);

        Assert.Equal(256, block.Length);
        Assert.Equal(2u, BinaryPrimitives.ReadUInt32LittleEndian(block));
        Assert.Equal(0L, BinaryPrimitives.ReadInt64LittleEndian(block.AsSpan(24))); // MaximumSize 0: the child takes the parent's size
        Assert.Equal(0x0000_1234_5678_9ABCL, BinaryPrimitives.ReadInt64LittleEndian(block.AsSpan(48)));
        Assert.Equal(0L, BinaryPrimitives.ReadInt64LittleEndian(block.AsSpan(56))); // SourcePath stays null
        Assert.All(block.AsSpan(68, 20).ToArray(), x => Assert.Equal(0, x));        // ParentVirtualStorageType unknown by default

        byte[] typed = VirtDiskNative.CreateDifferencingParametersV2(pointer, explicitParentType: true);
        Assert.Equal(3u, BinaryPrimitives.ReadUInt32LittleEndian(typed.AsSpan(68)));
        Assert.Equal(VirtDiskNative.VhdxType().VendorId, new Guid(typed.AsSpan(72, 16)));
    }

    [Fact]
    public void A_pinned_string_gives_the_native_a_pointer_to_the_nul_terminated_path()
    {
        // What WindowsVirtualDiskService.CreateDifferencing does, without calling VirtDisk.
        GCHandle pinned = GCHandle.Alloc(@"D:\DMS\base.vhdx" + "\0", GCHandleType.Pinned);
        try
        {
            byte[] block = VirtDiskNative.CreateDifferencingParametersV2(pinned.AddrOfPinnedObject());
            IntPtr pointer = new(BinaryPrimitives.ReadInt64LittleEndian(block.AsSpan(48)));
            Assert.Equal(@"D:\DMS\base.vhdx", Marshal.PtrToStringUni(pointer));
        }
        finally
        {
            pinned.Free();
        }
    }

    [Fact]
    public void The_info_request_carries_the_version_and_the_decoders_read_the_union_at_offset_8()
    {
        byte[] request = VirtDiskInfoCodec.InfoRequest(VirtDiskInfoCodec.InfoParentIdentifier, 32);
        Assert.Equal(32, request.Length);
        Assert.Equal(4u, BinaryPrimitives.ReadUInt32LittleEndian(request));
        Assert.Throws<ArgumentOutOfRangeException>(() => VirtDiskInfoCodec.InfoRequest(2, 4));

        var id = Guid.Parse("a1b2c3d4-0000-4000-8000-0123456789ab");
        id.TryWriteBytes(request.AsSpan(8));
        Assert.Equal(id, VirtDiskInfoCodec.DecodeGuid(request));
        Assert.Null(VirtDiskInfoCodec.DecodeGuid(new byte[16]));

        BinaryPrimitives.WriteUInt32LittleEndian(request.AsSpan(8), 4);
        Assert.Equal(VirtualDiskSubtype.Differencing, VirtDiskInfoCodec.DecodeUInt32(request));
        Assert.Null(VirtDiskInfoCodec.DecodeUInt32(new byte[10]));
    }

    private static byte[] ParentLocationBuffer(bool resolved, params string[] paths)
    {
        var bytes = new List<byte>();
        bytes.AddRange(new byte[8]);
        bytes.AddRange(BitConverter.GetBytes(resolved ? 1u : 0u));
        foreach (string p in paths)
        {
            bytes.AddRange(Encoding.Unicode.GetBytes(p + "\0"));
        }

        bytes.AddRange(new byte[2]); // the list's second NUL
        return bytes.ToArray();
    }

    [Fact]
    public void The_parent_location_decoder_reads_the_resolved_flag_and_the_double_nul_list()
    {
        byte[] one = ParentLocationBuffer(true, @"D:\DMS\base.vhdx");
        var (resolved, paths) = VirtDiskInfoCodec.DecodeParentLocation(one, one.Length)!.Value;
        Assert.True(resolved);
        Assert.Equal(new[] { @"D:\DMS\base.vhdx" }, paths.ToArray());

        byte[] many = ParentLocationBuffer(false, @"..\base.vhdx", @"D:\DMS\base.vhdx");
        var unresolved = VirtDiskInfoCodec.DecodeParentLocation(many, many.Length)!.Value;
        Assert.False(unresolved.Resolved);
        Assert.Equal(2, unresolved.Paths.Count);

        // Trailing garbage after the terminator is ignored; a buffer without a terminator keeps its last path; too short is unknown.
        byte[] padded = one.Concat(Enumerable.Repeat((byte)0x41, 40)).ToArray();
        Assert.Single(VirtDiskInfoCodec.DecodeParentLocation(padded, padded.Length)!.Value.Paths);
        byte[] unterminated = ParentLocationBuffer(true, "X:\\a.vhdx").SkipLast(4).ToArray();
        Assert.Equal(new[] { "X:\\a.vhdx" }, VirtDiskInfoCodec.DecodeParentLocation(unterminated, unterminated.Length)!.Value.Paths.ToArray());
        Assert.Null(VirtDiskInfoCodec.DecodeParentLocation(new byte[8], 8));
    }

    // ---------- fake differencing disk service ----------

    [Fact]
    public void The_fake_differencing_service_links_children_to_parents_and_never_overwrites()
    {
        var disks = new FakeDifferencingDiskService();
        Guid baseId = disks.AddParent(@"D:\DMS\base.vhdx");

        Assert.Null(disks.CreateDifferencing(@"D:\DMS\a.vhdx", @"D:\DMS\base.vhdx"));
        Assert.NotNull(disks.CreateDifferencing(@"D:\DMS\a.vhdx", @"D:\DMS\base.vhdx"));
        Assert.NotNull(disks.CreateDifferencing(@"D:\DMS\b.vhdx", @"D:\DMS\missing.vhdx"));

        VirtualDiskParentInfo parent = disks.GetParentInfo(@"D:\DMS\a.vhdx");
        Assert.True(parent.IsDifferencing);
        Assert.True(parent.ParentResolved);
        Assert.Equal(new[] { @"D:\DMS\base.vhdx" }, parent.ParentPaths.ToArray());
        Assert.Equal(baseId, parent.ParentIdentifier);

        Assert.False(disks.GetParentInfo(@"D:\DMS\base.vhdx").IsDifferencing);
        Assert.True(disks.GetIdentifiers(@"D:\DMS\a.vhdx").IsDifferencing);
        Assert.Null(disks.GetIdentifiers(@"D:\nope.vhdx").Identifier); // unknown stays null, never defaulted
        Assert.Null(disks.GetParentInfo(@"D:\nope.vhdx").IsDifferencing);
    }
}
