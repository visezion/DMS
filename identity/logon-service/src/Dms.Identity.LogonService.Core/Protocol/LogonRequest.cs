using System.Security.Cryptography;
using System.Text.Json;

namespace Dms.Identity.LogonService.Protocol;

/// <summary>
/// The tile request (contract section 2). Passwords are held as char arrays, never as strings, and are zeroed by <see cref="Dispose"/>.
/// <see cref="ToString"/> is deliberately content-free so that an accidental interpolation cannot leak a secret.
/// </summary>
public sealed class LogonRequest : IDisposable
{
    public const int MaxUsernameLength = 256;
    public const int MaxPasswordLength = 1024;
    private static readonly HashSet<string> Operations = ["logon", "unlock", "change_password"];

    public string Op { get; private set; } = "";

    public string Username { get; private set; } = "";

    public char[] Password { get; private set; } = [];

    public char[] NewPassword { get; private set; } = [];

    public string RequestId { get; private set; } = "";

    public int SessionId { get; private set; }

    public string Usage { get; private set; } = "";

    /// <summary>Parses and validates the body. Throws <see cref="ProtocolException"/> with a short reason code (no content).</summary>
    public static LogonRequest Parse(ReadOnlySpan<byte> utf8)
    {
        var result = new LogonRequest();
        bool ok = false;
        try
        {
            int version = 0;
            var reader = new Utf8JsonReader(utf8, new JsonReaderOptions { CommentHandling = JsonCommentHandling.Disallow, MaxDepth = 8 });
            if (!reader.Read() || reader.TokenType != JsonTokenType.StartObject)
            {
                throw new ProtocolException("bad_json");
            }

            while (reader.Read() && reader.TokenType != JsonTokenType.EndObject)
            {
                if (reader.TokenType != JsonTokenType.PropertyName)
                {
                    throw new ProtocolException("bad_json");
                }

                string name = reader.GetString() ?? "";
                if (!reader.Read())
                {
                    throw new ProtocolException("bad_json");
                }

                switch (name)
                {
                    case "v":
                        version = reader.TokenType == JsonTokenType.Number && reader.TryGetInt32(out int v) ? v : -1;
                        break;
                    case "op":
                        result.Op = ReadString(ref reader);
                        break;
                    case "username":
                        result.Username = ReadString(ref reader);
                        break;
                    case "request_id":
                        result.RequestId = ReadString(ref reader);
                        break;
                    case "password":
                        Wipe(result.Password);
                        result.Password = ReadSecret(ref reader);
                        break;
                    case "new_password":
                        Wipe(result.NewPassword);
                        result.NewPassword = ReadSecret(ref reader);
                        break;
                    case "client":
                        ReadClient(ref reader, result);
                        break;
                    default:
                        reader.Skip();
                        break;
                }
            }

            if (reader.TokenType != JsonTokenType.EndObject)
            {
                throw new ProtocolException("bad_json");
            }

            result.Validate(version);
            ok = true;
            return result;
        }
        catch (JsonException)
        {
            throw new ProtocolException("bad_json");
        }
        catch (InvalidOperationException)
        {
            throw new ProtocolException("bad_json");
        }
        finally
        {
            if (!ok)
            {
                result.Dispose();
            }
        }
    }

    public void Dispose()
    {
        CryptographicOperations.ZeroMemory(System.Runtime.InteropServices.MemoryMarshal.AsBytes(Password.AsSpan()));
        CryptographicOperations.ZeroMemory(System.Runtime.InteropServices.MemoryMarshal.AsBytes(NewPassword.AsSpan()));
    }

    // A repeated key must not leave the first value behind unwiped.
    private static void Wipe(char[] secret) => CryptographicOperations.ZeroMemory(System.Runtime.InteropServices.MemoryMarshal.AsBytes(secret.AsSpan()));

    public override string ToString() => $"LogonRequest(op={Op}, request_id={RequestId})";

    private void Validate(int version)
    {
        if (version != 1)
        {
            throw new ProtocolException("unsupported_version");
        }

        if (!Operations.Contains(Op))
        {
            throw new ProtocolException("bad_op");
        }

        if (Username.Length is 0 or > MaxUsernameLength || HasControlChars(Username))
        {
            throw new ProtocolException("bad_username");
        }

        if (Password.Length is 0 or > MaxPasswordLength)
        {
            throw new ProtocolException("bad_password");
        }

        if (Op == "change_password" && NewPassword.Length is 0 or > MaxPasswordLength)
        {
            throw new ProtocolException("bad_new_password");
        }

        if (Op != "change_password" && NewPassword.Length != 0)
        {
            throw new ProtocolException("unexpected_new_password");
        }

        // The id is only a correlation value: keep it if it is short and printable, otherwise issue a fresh one.
        if (RequestId.Length is 0 or > 64 || HasControlChars(RequestId))
        {
            RequestId = Guid.NewGuid().ToString();
        }
    }

    private static bool HasControlChars(string value)
    {
        foreach (char c in value)
        {
            if (char.IsControl(c))
            {
                return true;
            }
        }

        return false;
    }

    private static string ReadString(ref Utf8JsonReader reader)
    {
        if (reader.TokenType != JsonTokenType.String)
        {
            throw new ProtocolException("bad_field_type");
        }

        return reader.GetString() ?? "";
    }

    private static char[] ReadSecret(ref Utf8JsonReader reader)
    {
        if (reader.TokenType != JsonTokenType.String)
        {
            throw new ProtocolException("bad_field_type");
        }

        char[] scratch = new char[reader.HasValueSequence ? checked((int)reader.ValueSequence.Length) : reader.ValueSpan.Length];
        try
        {
            int count = reader.CopyString(scratch);
            return scratch.AsSpan(0, count).ToArray();
        }
        finally
        {
            CryptographicOperations.ZeroMemory(System.Runtime.InteropServices.MemoryMarshal.AsBytes(scratch.AsSpan()));
        }
    }

    private static void ReadClient(ref Utf8JsonReader reader, LogonRequest target)
    {
        if (reader.TokenType != JsonTokenType.StartObject)
        {
            throw new ProtocolException("bad_field_type");
        }

        while (reader.Read() && reader.TokenType != JsonTokenType.EndObject)
        {
            string name = reader.GetString() ?? "";
            reader.Read();
            if (name == "session_id" && reader.TokenType == JsonTokenType.Number && reader.TryGetInt32(out int session))
            {
                target.SessionId = session;
            }
            else if (name == "usage" && reader.TokenType == JsonTokenType.String)
            {
                string usage = reader.GetString() ?? "";
                target.Usage = usage.Length <= 32 ? usage : "";
            }
            else
            {
                reader.Skip();
            }
        }
    }
}
