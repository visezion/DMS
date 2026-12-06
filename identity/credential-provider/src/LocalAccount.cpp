#include "LocalAccount.h"

#include <windows.h>

namespace dms {

bool ClassifyLocalAccount(const std::wstring& typed, const std::wstring& computerName, std::wstring& localUser) {
    localUser.clear();
    const size_t slash = typed.find(L'\\');
    if (slash == std::wstring::npos || slash == 0 || slash + 1 >= typed.size()) {
        return false;  // no backslash (plain name, x@realm), nothing before it or nothing after it
    }
    const std::wstring prefix = typed.substr(0, slash);
    bool match = (prefix == L".");
    if (!match && !computerName.empty()) {
        match = CompareStringOrdinal(prefix.c_str(), static_cast<int>(prefix.size()), computerName.c_str(), static_cast<int>(computerName.size()), TRUE) == CSTR_EQUAL;
    }
    if (!match) return false;

    const std::wstring name = typed.substr(slash + 1);
    for (wchar_t c : name) {
        if (c < 0x20 || c == L'\\' || c == L'/') return false;
    }
    localUser = name;
    return true;
}

}  // namespace dms
