using System.Collections.Concurrent;
using System.ComponentModel;
using System.IO.Pipes;
using System.Runtime.InteropServices;
using System.Security.Principal;
using Dms.Freeze.Core.Protocol;

namespace Dms.Freeze.Service.Pipe;

/// <summary>Decides who is on the other end of a connected pipe.</summary>
internal interface ICallerVerifier
{
    /// <summary>Called for EVERY request (never cached per connection). Unidentifiable callers are <see cref="CallerKind.Other"/>.</summary>
    CallerInfo Identify(NamedPipeServerStream pipe);
}

/// <summary>
/// Impersonates the client of the pipe for the instant it takes to read its token (user SID and groups with their attributes),
/// reverts, and classifies the token with <see cref="CallerClassifier"/>. An identification level token is enough: nothing is
/// ever done AS the client.
/// </summary>
internal sealed class WindowsCallerVerifier : ICallerVerifier
{
    private static readonly TimeSpan NameLookupTimeout = TimeSpan.FromSeconds(2);

    private readonly string? _testAllowedSid;
    private readonly ConcurrentDictionary<string, string> _names = new(StringComparer.OrdinalIgnoreCase);

    /// <param name="testAllowedSid">Test hook: a SID treated like an elevated administrator. Never set outside tests.</param>
    public WindowsCallerVerifier(string? testAllowedSid = null)
    {
        _testAllowedSid = testAllowedSid;
    }

    public CallerInfo Identify(NamedPipeServerStream pipe)
    {
        TokenFacts? facts = null;
        try
        {
            pipe.RunAsClient(() => facts = ReadThreadTokenFacts());
        }
        catch (Exception ex) when (ex is IOException or InvalidOperationException or Win32Exception or UnauthorizedAccessException)
        {
            facts = null;
        }

        if (facts is null)
        {
            return new CallerInfo(CallerKind.Other, "unknown", "unknown");
        }

        CallerInfo classified = CallerClassifier.Classify(facts, _testAllowedSid);
        return classified with { Name = ResolveName(classified.Sid) };
    }

    private string ResolveName(string sid)
    {
        if (string.Equals(sid, CallerClassifier.LocalSystemSid, StringComparison.OrdinalIgnoreCase))
        {
            return CallerInfo.System.Name;
        }

        return _names.GetOrAdd(sid, static s =>
        {
            try
            {
                Task<string> lookup = Task.Run(() => new SecurityIdentifier(s).Translate(typeof(NTAccount)).Value);
                return lookup.Wait(NameLookupTimeout) ? lookup.Result : s;
            }
            catch (Exception)
            {
                // IdentityNotMappedException, a domain controller that cannot be reached: the SID still identifies the caller.
                return s;
            }
        });
    }

    /// <summary>Facts of the token of the calling THREAD (the impersonated client). Throws when the thread is not impersonating.</summary>
    internal static TokenFacts ReadThreadTokenFacts()
    {
        if (!PipeNative.OpenThreadToken(PipeNative.GetCurrentThread(), PipeNative.TokenQuery, openAsSelf: true, out IntPtr token))
        {
            throw new Win32Exception(Marshal.GetLastWin32Error(), "The token of the pipe client could not be opened.");
        }

        try
        {
            return ReadFacts(token);
        }
        finally
        {
            PipeNative.CloseHandle(token);
        }
    }

    /// <summary>Facts of this process's own token (used by tests to check the classification against the real token).</summary>
    internal static TokenFacts ReadProcessTokenFacts()
    {
        if (!PipeNative.OpenProcessToken(PipeNative.GetCurrentProcess(), PipeNative.TokenQuery, out IntPtr token))
        {
            throw new Win32Exception(Marshal.GetLastWin32Error(), "The process token could not be opened.");
        }

        try
        {
            return ReadFacts(token);
        }
        finally
        {
            PipeNative.CloseHandle(token);
        }
    }

    private static TokenFacts ReadFacts(IntPtr token)
    {
        string userSid = ReadUserSid(token);
        return new TokenFacts(userSid, userSid, ReadGroups(token));
    }

    private static string ReadUserSid(IntPtr token)
    {
        IntPtr buffer = QueryToken(token, PipeNative.TokenUserClass);
        try
        {
            // TOKEN_USER starts with a SID_AND_ATTRIBUTES whose first field is the SID pointer.
            return new SecurityIdentifier(Marshal.ReadIntPtr(buffer)).Value;
        }
        finally
        {
            Marshal.FreeHGlobal(buffer);
        }
    }

    private static IReadOnlyList<TokenGroup> ReadGroups(IntPtr token)
    {
        IntPtr buffer = QueryToken(token, PipeNative.TokenGroupsClass);
        try
        {
            // TOKEN_GROUPS: DWORD GroupCount, then (after pointer alignment) an array of SID_AND_ATTRIBUTES.
            int count = Marshal.ReadInt32(buffer);
            int elementSize = Marshal.SizeOf<PipeNative.SidAndAttributes>();
            var groups = new List<TokenGroup>(count);
            for (int i = 0; i < count; i++)
            {
                int offset = IntPtr.Size + (i * elementSize);
                var element = Marshal.PtrToStructure<PipeNative.SidAndAttributes>(buffer + offset);
                string sid = new SecurityIdentifier(element.Sid).Value;
                bool enabled = (element.Attributes & PipeNative.SeGroupEnabled) != 0;
                bool denyOnly = (element.Attributes & PipeNative.SeGroupUseForDenyOnly) != 0;
                groups.Add(new TokenGroup(sid, enabled, denyOnly));
            }

            return groups;
        }
        finally
        {
            Marshal.FreeHGlobal(buffer);
        }
    }

    /// <summary>Calls GetTokenInformation twice (size, then data). The caller frees the returned buffer.</summary>
    private static IntPtr QueryToken(IntPtr token, int informationClass)
    {
        PipeNative.GetTokenInformation(token, informationClass, IntPtr.Zero, 0, out int needed);
        if (needed <= 0)
        {
            throw new Win32Exception(Marshal.GetLastWin32Error(), "The size of the token information could not be read.");
        }

        IntPtr buffer = Marshal.AllocHGlobal(needed);
        try
        {
            if (!PipeNative.GetTokenInformation(token, informationClass, buffer, needed, out _))
            {
                throw new Win32Exception(Marshal.GetLastWin32Error(), "The token information could not be read.");
            }

            return buffer;
        }
        catch
        {
            Marshal.FreeHGlobal(buffer);
            throw;
        }
    }
}
