#include <windows.h>
#include <ntsecapi.h>

#include <cstring>
#include <string>
#include <vector>

#include "KerbPack.h"
#include "TestFramework.h"

using namespace dms;

namespace {

// Reads back a packed UNICODE_STRING whose Buffer is an offset; returns false if it points outside the packed buffer.
bool ReadString(const std::vector<uint8_t>& buf, const UNICODE_STRING& s, std::wstring& out) {
    size_t offset = reinterpret_cast<uintptr_t>(s.Buffer);
    if (s.Length != s.MaximumLength || (s.Length % 2) != 0) return false;
    if (offset < sizeof(KERB_INTERACTIVE_UNLOCK_LOGON) || offset > buf.size() || s.Length > buf.size() - offset) return false;
    out.assign(reinterpret_cast<const wchar_t*>(buf.data() + offset), s.Length / sizeof(wchar_t));
    return true;
}

}  // namespace

TEST(KerbPack_logon_layout_offsets_and_lengths) {
    const wchar_t* domain = L"DMSLAB";
    const wchar_t* user = L"jdoe";
    const wchar_t* password = L"p@ss w0rd";
    size_t size = KerbPackedSize(domain, user, password);
    CHECK_EQ(size, sizeof(KERB_INTERACTIVE_UNLOCK_LOGON) + (6 + 4 + 9) * sizeof(wchar_t));

    std::vector<uint8_t> buf(size, 0xCC);
    CHECK(KerbPack(LogonKind::Logon, domain, user, password, buf.data(), buf.size()));

    const auto* unlock = reinterpret_cast<const KERB_INTERACTIVE_UNLOCK_LOGON*>(buf.data());
    CHECK(unlock->Logon.MessageType == KerbInteractiveLogon);
    CHECK_EQ(unlock->LogonId.LowPart, static_cast<DWORD>(0));
    CHECK_EQ(unlock->LogonId.HighPart, static_cast<LONG>(0));

    std::wstring d, u, p;
    CHECK(ReadString(buf, unlock->Logon.LogonDomainName, d));
    CHECK(ReadString(buf, unlock->Logon.UserName, u));
    CHECK(ReadString(buf, unlock->Logon.Password, p));
    CHECK_EQ(d, std::wstring(domain));
    CHECK_EQ(u, std::wstring(user));
    CHECK_EQ(p, std::wstring(password));

    // The strings follow each other with no gaps and no terminators, filling the buffer exactly.
    size_t domainOffset = reinterpret_cast<uintptr_t>(unlock->Logon.LogonDomainName.Buffer);
    size_t userOffset = reinterpret_cast<uintptr_t>(unlock->Logon.UserName.Buffer);
    size_t passwordOffset = reinterpret_cast<uintptr_t>(unlock->Logon.Password.Buffer);
    CHECK_EQ(domainOffset, sizeof(KERB_INTERACTIVE_UNLOCK_LOGON));
    CHECK_EQ(userOffset, domainOffset + 12);
    CHECK_EQ(passwordOffset, userOffset + 8);
    CHECK_EQ(passwordOffset + 18, buf.size());
}

TEST(KerbPack_unlock_uses_workstation_unlock_message) {
    size_t size = KerbPackedSize(L"D", L"u", L"p");
    std::vector<uint8_t> buf(size);
    CHECK(KerbPack(LogonKind::Unlock, L"D", L"u", L"p", buf.data(), buf.size()));
    const auto* unlock = reinterpret_cast<const KERB_INTERACTIVE_UNLOCK_LOGON*>(buf.data());
    CHECK(unlock->Logon.MessageType == KerbWorkstationUnlockLogon);
}

TEST(KerbPack_empty_password_is_representable_but_empty_names_are_not) {
    size_t size = KerbPackedSize(L"D", L"u", L"");
    CHECK(size != 0);
    std::vector<uint8_t> buf(size);
    CHECK(KerbPack(LogonKind::Logon, L"D", L"u", L"", buf.data(), buf.size()));
    const auto* unlock = reinterpret_cast<const KERB_INTERACTIVE_UNLOCK_LOGON*>(buf.data());
    CHECK_EQ(static_cast<int>(unlock->Logon.Password.Length), 0);

    CHECK_EQ(KerbPackedSize(L"", L"u", L"p"), static_cast<size_t>(0));
    CHECK_EQ(KerbPackedSize(L"D", L"", L"p"), static_cast<size_t>(0));
    CHECK_EQ(KerbPackedSize(nullptr, L"u", L"p"), static_cast<size_t>(0));
}

TEST(KerbPack_rejects_small_buffers_and_oversize_strings) {
    size_t size = KerbPackedSize(L"DOM", L"user", L"pw");
    std::vector<uint8_t> small(size - 1);
    CHECK(!KerbPack(LogonKind::Logon, L"DOM", L"user", L"pw", small.data(), small.size()));
    CHECK(!KerbPack(LogonKind::Logon, L"DOM", L"user", L"pw", nullptr, size));

    std::wstring big(kMaxPackedStringChars + 1, L'a');
    CHECK_EQ(KerbPackedSize(L"DOM", L"user", big.c_str()), static_cast<size_t>(0));
}

TEST(KerbPack_handles_unicode_text) {
    const wchar_t* password = L"päss€\U0001F600";
    size_t size = KerbPackedSize(L"DÖM", L"jü", password);
    std::vector<uint8_t> buf(size);
    CHECK(KerbPack(LogonKind::Logon, L"DÖM", L"jü", password, buf.data(), buf.size()));
    const auto* unlock = reinterpret_cast<const KERB_INTERACTIVE_UNLOCK_LOGON*>(buf.data());
    std::wstring p;
    CHECK(ReadString(buf, unlock->Logon.Password, p));
    CHECK_EQ(p, std::wstring(password));
}
