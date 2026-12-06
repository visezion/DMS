#include "KerbPack.h"

#include <windows.h>
#include <ntsecapi.h>

#include <cstring>

namespace dms {

namespace {

size_t Len(const wchar_t* s) {
    size_t n = 0;
    while (n <= kMaxPackedStringChars && s[n]) ++n;
    return n;
}

// Copies the characters (without NUL) after the structure and records an offset-based UNICODE_STRING.
void PackString(UNICODE_STRING& target, const wchar_t* text, size_t chars, uint8_t* base, size_t& cursor) {
    size_t bytes = chars * sizeof(wchar_t);
    std::memcpy(base + cursor, text, bytes);
    target.Length = static_cast<USHORT>(bytes);
    target.MaximumLength = static_cast<USHORT>(bytes);
    target.Buffer = reinterpret_cast<PWSTR>(static_cast<uintptr_t>(cursor));
    cursor += bytes;
}

}  // namespace

size_t KerbPackedSize(const wchar_t* domain, const wchar_t* user, const wchar_t* password) {
    if (!domain || !user || !password) return 0;
    size_t d = Len(domain), u = Len(user), p = Len(password);
    if (d == 0 || u == 0 || d > kMaxPackedStringChars || u > kMaxPackedStringChars || p > kMaxPackedStringChars) return 0;
    return sizeof(KERB_INTERACTIVE_UNLOCK_LOGON) + (d + u + p) * sizeof(wchar_t);
}

bool KerbPack(LogonKind kind, const wchar_t* domain, const wchar_t* user, const wchar_t* password, uint8_t* buffer, size_t size) {
    size_t needed = KerbPackedSize(domain, user, password);
    if (needed == 0 || buffer == nullptr || size < needed) return false;

    std::memset(buffer, 0, needed);
    KERB_INTERACTIVE_UNLOCK_LOGON* unlock = reinterpret_cast<KERB_INTERACTIVE_UNLOCK_LOGON*>(buffer);
    KERB_INTERACTIVE_LOGON& logon = unlock->Logon;
    logon.MessageType = (kind == LogonKind::Unlock) ? KerbWorkstationUnlockLogon : KerbInteractiveLogon;

    size_t cursor = sizeof(KERB_INTERACTIVE_UNLOCK_LOGON);
    PackString(logon.LogonDomainName, domain, Len(domain), buffer, cursor);
    PackString(logon.UserName, user, Len(user), buffer, cursor);
    PackString(logon.Password, password, Len(password), buffer, cursor);
    // LogonId stays zero: Winlogon fills it for unlock.
    return cursor == needed;
}

}  // namespace dms
