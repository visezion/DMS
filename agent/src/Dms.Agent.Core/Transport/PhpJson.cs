using System.Globalization;
using System.Text;
using System.Text.Json;

namespace Dms.Agent.Core.Transport;

/// <summary>
/// Writes JSON byte-for-byte the way the server's PHP <c>json_encode(..., JSON_UNESCAPED_SLASHES [| JSON_UNESCAPED_UNICODE])</c> does, so
/// the agent can rebuild the exact text the server signed (finding E-lab-4). System.Text.Json cannot: its default encoder escapes
/// <c>"&amp;&lt;&gt;'+</c> and writes upper-case hex, its relaxed encoder still escapes emoji, and PHP writes lower-case hex.
/// </summary>
internal static class PhpJson
{
    /// <param name="value">A payload value: a <see cref="JsonElement"/> as delivered, or a plain object (serialised first).</param>
    /// <param name="unescapedUnicode">PHP <c>JSON_UNESCAPED_UNICODE</c>: non-ASCII as raw UTF-8 instead of <c>\uXXXX</c>.</param>
    /// <param name="sortKeys">Object keys in ordinal order (the server's canonical form) instead of delivery order (the wire form).</param>
    /// <param name="emptyArrayAsObject">
    /// The server's canonical hash renders an empty array as <c>{}</c> (its list test treats an empty PHP array as associative), although the
    /// wire form is <c>[]</c>. Hash enforcement is on by default, so the agent must also accept that form.
    /// </param>
    public static string Encode(object? value, bool unescapedUnicode, bool sortKeys, bool emptyArrayAsObject = false)
    {
        StringBuilder sb = new();
        Write(sb, value is JsonElement element ? element : JsonSerializer.SerializeToElement(value), unescapedUnicode, sortKeys, emptyArrayAsObject);
        return sb.ToString();
    }

    private static void Write(StringBuilder sb, JsonElement element, bool unescapedUnicode, bool sortKeys, bool emptyArrayAsObject)
    {
        switch (element.ValueKind)
        {
            case JsonValueKind.Object:
                IEnumerable<JsonProperty> properties = sortKeys
                    ? element.EnumerateObject().OrderBy(p => p.Name, StringComparer.Ordinal)
                    : element.EnumerateObject();
                sb.Append('{');
                bool first = true;
                foreach (JsonProperty property in properties)
                {
                    if (!first)
                    {
                        sb.Append(',');
                    }

                    first = false;
                    WriteString(sb, property.Name, unescapedUnicode);
                    sb.Append(':');
                    Write(sb, property.Value, unescapedUnicode, sortKeys, emptyArrayAsObject);
                }

                sb.Append('}');
                break;
            case JsonValueKind.Array:
                if (emptyArrayAsObject && element.GetArrayLength() == 0)
                {
                    sb.Append("{}");
                    break;
                }

                sb.Append('[');
                int index = 0;
                foreach (JsonElement item in element.EnumerateArray())
                {
                    if (index++ > 0)
                    {
                        sb.Append(',');
                    }

                    Write(sb, item, unescapedUnicode, sortKeys, emptyArrayAsObject);
                }

                sb.Append(']');
                break;
            case JsonValueKind.String:
                WriteString(sb, element.GetString() ?? string.Empty, unescapedUnicode);
                break;
            case JsonValueKind.Number:
                // The server's own json_encode wrote this number on the wire; PHP writes it the same way when signing.
                sb.Append(element.GetRawText());
                break;
            case JsonValueKind.True:
                sb.Append("true");
                break;
            case JsonValueKind.False:
                sb.Append("false");
                break;
            default:
                sb.Append("null");
                break;
        }
    }

    /// <summary>PHP's php_json_escape_string with JSON_UNESCAPED_SLASHES.</summary>
    internal static void WriteString(StringBuilder sb, string value, bool unescapedUnicode)
    {
        sb.Append('"');
        foreach (char c in value)
        {
            switch (c)
            {
                case '"': sb.Append("\\\""); break;
                case '\\': sb.Append("\\\\"); break;
                case '\b': sb.Append("\\b"); break;
                case '\f': sb.Append("\\f"); break;
                case '\n': sb.Append("\\n"); break;
                case '\r': sb.Append("\\r"); break;
                case '\t': sb.Append("\\t"); break;
                default:
                    // Control characters always, U+2028/U+2029 always (no JSON_UNESCAPED_LINE_TERMINATORS), other non-ASCII unless
                    // JSON_UNESCAPED_UNICODE; astral characters come out as their two UTF-16 surrogates, like PHP.
                    if (c < 0x20 || c == 0x2028 || c == 0x2029 || (c > 0x7F && !unescapedUnicode))
                    {
                        sb.Append("\\u").Append(((int)c).ToString("x4", CultureInfo.InvariantCulture));
                    }
                    else
                    {
                        sb.Append(c);
                    }

                    break;
            }
        }

        sb.Append('"');
    }
}
