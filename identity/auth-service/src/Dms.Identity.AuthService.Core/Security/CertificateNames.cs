using System.Formats.Asn1;
using System.Net;
using System.Security.Cryptography.X509Certificates;

namespace Dms.Identity.AuthService.Security;

/// <summary>Reads the subject alternative names of a certificate without depending on newer framework APIs.</summary>
public static class CertificateNames
{
    private const string SubjectAltNameOid = "2.5.29.17";

    public static IReadOnlyList<string> DnsNames(X509Certificate2 cert) => Read(cert, 2).Select(v => v.Text).ToList();

    public static IReadOnlyList<string> Uris(X509Certificate2 cert) => Read(cert, 6).Select(v => v.Text).ToList();

    public static IReadOnlyList<IPAddress> IpAddresses(X509Certificate2 cert) => Read(cert, 7).Select(v => new IPAddress(v.Raw)).ToList();

    public static bool HasSubjectAltName(X509Certificate2 cert) => cert.Extensions[SubjectAltNameOid] is not null;

    /// <summary>The common name of the subject, or <c>null</c>.</summary>
    public static string? CommonName(X509Certificate2 cert) => cert.GetNameInfo(X509NameType.SimpleName, false) is { Length: > 0 } cn ? cn : null;

    private static IEnumerable<(string Text, byte[] Raw)> Read(X509Certificate2 cert, int tagValue)
    {
        var extension = cert.Extensions[SubjectAltNameOid];
        if (extension is null)
        {
            yield break;
        }

        var results = new List<(string, byte[])>();
        try
        {
            var seq = new AsnReader(extension.RawData, AsnEncodingRules.DER).ReadSequence();
            while (seq.HasData)
            {
                var tag = seq.PeekTag();
                if (tag.TagClass == TagClass.ContextSpecific && tag.TagValue == tagValue)
                {
                    byte[] raw = seq.ReadOctetString(tag);
                    results.Add((System.Text.Encoding.ASCII.GetString(raw), raw));
                }
                else
                {
                    seq.ReadEncodedValue();
                }
            }
        }
        catch (AsnContentException)
        {
            // A malformed extension simply yields no names; the certificate will then fail the name match.
        }

        foreach (var r in results)
        {
            yield return r;
        }
    }
}
