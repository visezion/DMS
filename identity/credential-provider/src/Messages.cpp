#include "Messages.h"

namespace dms {

std::wstring SanitizeForDisplay(const std::string& utf8, size_t maxChars) {
    std::wstring wide = Utf8ToWide(utf8);
    std::wstring out;
    for (wchar_t c : wide) {
        if (c < 0x20 || c == 0x7F) {
            if (c == L'\n' || c == L'\t') out.push_back(L' ');
            continue;
        }
        out.push_back(c);
        if (out.size() >= maxChars) break;
    }
    // trim
    while (!out.empty() && out.back() == L' ') out.pop_back();
    size_t start = 0;
    while (start < out.size() && out[start] == L' ') ++start;
    return out.substr(start);
}

std::wstring ResultMessage(Result result, const std::string& serverMessage) {
    std::wstring fromServer = SanitizeForDisplay(serverMessage, 200);
    if (result != Result::Ok && !fromServer.empty()) return fromServer;

    switch (result) {
        case Result::Ok: return fromServer.empty() ? L"Signing in..." : fromServer;
        case Result::Denied: return L"The user name or password is incorrect.";
        case Result::Locked: return L"This account is locked. Try again later or contact your administrator.";
        case Result::Disabled: return L"This account is disabled. Contact your administrator.";
        case Result::Expired: return L"Your password has expired. Contact your administrator.";
        case Result::MustChange: return L"You must change your password before signing in.";
        case Result::Unavailable: return L"The sign-in service is not available right now. Try again in a moment, or use the standard sign-in.";
        default: return L"Sign-in could not be completed. Please try again.";
    }
}

std::wstring TransportMessage(Transport failure) {
    switch (failure) {
        case Transport::NotRunning:
            return L"The DMS sign-in service is not running. Use the standard sign-in or ask your administrator.";
        case Transport::ServerNotSystem:
            return L"The DMS sign-in service could not be verified, so nothing was sent. Use the standard sign-in.";
        case Transport::Timeout:
            return L"The sign-in service did not answer in time. Try again, or use the standard sign-in.";
        case Transport::TooLarge:
            return L"The entered text is too long.";
        case Transport::Ok:
            return L"";
        default:
            return L"The sign-in service returned an unexpected answer. Try again, or use the standard sign-in.";
    }
}

std::wstring NtStatusMessage(uint32_t status, uint32_t substatus) {
    // For a generic logon failure the substatus carries the real reason.
    uint32_t code = (status == kStatusLogonFailure && substatus != 0) ? substatus : status;
    switch (code) {
        case kStatusLogonFailure:
        case kStatusWrongPassword:
        case kStatusNoSuchUser:
            return L"The user name or password is incorrect.";
        case kStatusPasswordRestriction:
            return L"The new password does not meet the password requirements.";
        case kStatusAccountDisabled:
            return L"This account is disabled. Contact your administrator.";
        case kStatusAccountLockedOut:
            return L"This account is locked. Try again later or contact your administrator.";
        case kStatusPasswordExpired:
        case kStatusPasswordMustChange:
            return L"Your password must be changed before you can sign in.";
        case kStatusAccountExpired:
            return L"This account has expired. Contact your administrator.";
        case kStatusAccountRestriction:
            return L"This account cannot sign in right now because of a restriction.";
        case kStatusInvalidLogonHours:
            return L"You are not allowed to sign in at this time.";
        case kStatusInvalidWorkstation:
            return L"You are not allowed to sign in on this computer.";
        case kStatusNoLogonServers:
        case kStatusDomainControllerNotFound:
        case kStatusNetlogonNotStarted:
            return L"No domain controller could be reached. Check the network connection and try again.";
        case kStatusTimeDifferenceAtDc:
            return L"The clock of this computer differs too much from the domain controller.";
        case kStatusTrustedRelationshipFailure:
        case kStatusTrustedDomainFailure:
            return L"This computer has lost its trust relationship with the domain. Contact your administrator.";
        default:
            return L"Sign-in did not succeed. Try again, or contact your administrator.";
    }
}

}  // namespace dms
