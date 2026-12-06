using System.Security.Cryptography;
using System.Text;

namespace Dms.Identity.AuthService.Directory;

/// <summary>Escaping and wire-format helpers for LDAP. Kept free of any connection code so they can be tested on their own.</summary>
public static class LdapEncoding
{
    /// <summary>OpenLDAP Password Modify extended operation (RFC 3062).</summary>
    public const string PasswordModifyOid = "1.3.6.1.4.1.4203.1.11.1";

    /// <summary>Escapes a value for use inside a search filter (RFC 4515), so user input can never change the filter.</summary>
    public static string EscapeFilterValue(string value)
    {
        var sb = new StringBuilder(value.Length + 8);
        foreach (byte b in Encoding.UTF8.GetBytes(value))
        {
            if (b is (byte)'*' or (byte)'(' or (byte)')' or (byte)'\\' or 0 || b >= 0x80)
            {
                sb.Append('\\').Append(b.ToString("x2"));
            }
            else
            {
                sb.Append((char)b);
            }
        }

        return sb.ToString();
    }

    /// <summary>Escapes a value for use as a relative distinguished name component (RFC 4514).</summary>
    public static string EscapeDnValue(string value)
    {
        var sb = new StringBuilder(value.Length + 4);
        for (int i = 0; i < value.Length; i++)
        {
            char c = value[i];
            bool special = c is ',' or '+' or '"' or '\\' or '<' or '>' or ';' or '=' or '\0'
                || (i == 0 && c is ' ' or '#')
                || (i == value.Length - 1 && c == ' ');
            if (special)
            {
                sb.Append('\\');
            }

            sb.Append(c);
        }

        return sb.ToString();
    }

    /// <summary>
    /// The value Active Directory expects for <c>unicodePwd</c>: the password in double quotes, encoded as UTF-16LE.
    /// The caller must zero the returned array (<see cref="CryptographicOperations.ZeroMemory"/>) once the request has been sent.
    /// </summary>
    public static byte[] EncodeUnicodePwd(string password)
    {
        char[] quoted = new char[password.Length + 2];
        try
        {
            quoted[0] = '"';
            password.CopyTo(0, quoted, 1, password.Length);
            quoted[^1] = '"';
            return Encoding.Unicode.GetBytes(quoted);
        }
        finally
        {
            Array.Clear(quoted);
        }
    }

    /// <summary>
    /// BER encoding of <c>PasswdModifyRequestValue ::= SEQUENCE { userIdentity [0] OCTET STRING OPTIONAL, oldPasswd [1] OCTET STRING OPTIONAL, newPasswd [2] OCTET STRING OPTIONAL }</c>.
    /// The caller must zero the returned array afterwards.
    /// </summary>
    public static byte[] EncodePasswordModify(string userDn, string oldPassword, string newPassword)
    {
        byte[] user = Encoding.UTF8.GetBytes(userDn);
        byte[] oldBytes = Encoding.UTF8.GetBytes(oldPassword);
        byte[] newBytes = Encoding.UTF8.GetBytes(newPassword);
        try
        {
            // Hand-encoded (instead of AsnWriter) so the only copy of the passwords is in buffers this method can zero.
            int bodyLength = TlvLength(user.Length) + TlvLength(oldBytes.Length) + TlvLength(newBytes.Length);
            byte[] result = new byte[TlvLength(bodyLength)];
            int pos = 0;
            result[pos++] = 0x30; // SEQUENCE
            pos = WriteLength(result, pos, bodyLength);
            pos = WriteTlv(result, pos, 0x80, user);
            pos = WriteTlv(result, pos, 0x81, oldBytes);
            WriteTlv(result, pos, 0x82, newBytes);
            return result;
        }
        finally
        {
            CryptographicOperations.ZeroMemory(oldBytes);
            CryptographicOperations.ZeroMemory(newBytes);
        }
    }

    private static int LengthOfLength(int length) => length < 0x80 ? 1 : length <= 0xFF ? 2 : 3;

    private static int TlvLength(int contentLength) => 1 + LengthOfLength(contentLength) + contentLength;

    private static int WriteLength(byte[] buffer, int pos, int length)
    {
        if (length < 0x80)
        {
            buffer[pos++] = (byte)length;
        }
        else if (length <= 0xFF)
        {
            buffer[pos++] = 0x81;
            buffer[pos++] = (byte)length;
        }
        else
        {
            buffer[pos++] = 0x82;
            buffer[pos++] = (byte)(length >> 8);
            buffer[pos++] = (byte)length;
        }

        return pos;
    }

    private static int WriteTlv(byte[] buffer, int pos, byte tag, byte[] content)
    {
        buffer[pos++] = tag;
        pos = WriteLength(buffer, pos, content.Length);
        content.CopyTo(buffer, pos);
        return pos + content.Length;
    }
}
