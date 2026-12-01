using System.Security.Cryptography;

namespace Dms.Agent.Core.Identity;

/// <summary>Random passwords from the operating system's CSPRNG (uniform choice, no modulo bias), with every character class present so domain-style complexity rules are met.</summary>
public static class PasswordGenerator
{
    public const int MinLength = 16;
    public const int MaxLength = 64;
    private const string Lower = "abcdefghijkmnopqrstuvwxyz";   // no l
    private const string Upper = "ABCDEFGHJKLMNPQRSTUVWXYZ";     // no I, O
    private const string Digits = "23456789";                    // no 0, 1
    private const string Symbols = "!#$%&*+-=?@^_";              // nothing a shell, XML or a logon box mangles

    public static string Generate(int length = 24)
    {
        length = Math.Clamp(length, MinLength, MaxLength);
        string all = Lower + Upper + Digits + Symbols;
        char[] chars = new char[length];
        chars[0] = Pick(Lower);
        chars[1] = Pick(Upper);
        chars[2] = Pick(Digits);
        chars[3] = Pick(Symbols);
        for (int i = 4; i < length; i++)
        {
            chars[i] = Pick(all);
        }

        // Fisher-Yates so the required classes are not always at the front.
        for (int i = length - 1; i > 0; i--)
        {
            int j = RandomNumberGenerator.GetInt32(i + 1);
            (chars[i], chars[j]) = (chars[j], chars[i]);
        }

        return new string(chars);
    }

    private static char Pick(string alphabet) => alphabet[RandomNumberGenerator.GetInt32(alphabet.Length)];
}
