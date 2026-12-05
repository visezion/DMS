using System.Formats.Asn1;

namespace Dms.Identity.AuthService.Directory;

/// <summary>Error codes of the LDAP Password Policy response control (draft-behera-ldap-password-policy).</summary>
public enum PpolicyError
{
    PasswordExpired = 0,
    AccountLocked = 1,
    ChangeAfterReset = 2,
    PasswordModNotAllowed = 3,
    MustSupplyOldPassword = 4,
    InsufficientPasswordQuality = 5,
    PasswordTooShort = 6,
    PasswordTooYoung = 7,
    PasswordInHistory = 8,
}

/// <summary>The decoded Password Policy response control: an optional warning and an optional error.</summary>
public sealed record PpolicyResponse(int? SecondsBeforeExpiry, int? GraceLoginsRemaining, PpolicyError? Error)
{
    /// <summary>Object identifier of the control, for both the request and the response.</summary>
    public const string ControlOid = "1.3.6.1.4.1.42.2.27.8.5.1";

    /// <summary>
    /// Decodes <c>PasswordPolicyResponseValue ::= SEQUENCE { warning [0] CHOICE { timeBeforeExpiration [0] INTEGER, graceAuthNsRemaining [1] INTEGER } OPTIONAL,
    /// error [1] ENUMERATED OPTIONAL }</c>. Returns <c>null</c> for anything that does not parse, so a malformed control can never break a logon.
    /// </summary>
    public static PpolicyResponse? TryParse(byte[]? value)
    {
        if (value is null || value.Length == 0)
        {
            return null;
        }

        try
        {
            var reader = new AsnReader(value, AsnEncodingRules.BER);
            var seq = reader.ReadSequence();
            int? expiry = null, grace = null;
            PpolicyError? error = null;

            while (seq.HasData)
            {
                var tag = seq.PeekTag();
                if (tag.TagClass == TagClass.ContextSpecific && tag.TagValue == 0)
                {
                    // [0] is a CHOICE, so it is explicitly tagged and wraps an implicitly tagged INTEGER.
                    var warning = seq.ReadSequence(new Asn1Tag(TagClass.ContextSpecific, 0));
                    var inner = warning.PeekTag();
                    int number = (int)warning.ReadInteger(new Asn1Tag(TagClass.ContextSpecific, inner.TagValue));
                    if (inner.TagValue == 0) expiry = number;
                    else if (inner.TagValue == 1) grace = number;
                }
                else if (tag.TagClass == TagClass.ContextSpecific && tag.TagValue == 1)
                {
                    // The ENUMERATED is implicitly tagged [1]; ReadInteger accepts the custom tag and the encoding is the same.
                    int code = (int)seq.ReadInteger(new Asn1Tag(TagClass.ContextSpecific, 1));
                    error = Enum.IsDefined(typeof(PpolicyError), code) ? (PpolicyError)code : null;
                }
                else
                {
                    seq.ReadEncodedValue();
                }
            }

            return new PpolicyResponse(expiry, grace, error);
        }
        catch (Exception ex) when (ex is AsnContentException or InvalidOperationException or OverflowException)
        {
            return null;
        }
    }

    /// <summary>Maps the control to a bind outcome, or <c>null</c> when it carries no error.</summary>
    public BindOutcome? ToBindOutcome() => Error switch
    {
        PpolicyError.AccountLocked => BindOutcome.AccountLocked,
        PpolicyError.PasswordExpired => BindOutcome.PasswordExpired,
        PpolicyError.ChangeAfterReset => BindOutcome.MustChangePassword,
        _ => null,
    };
}
