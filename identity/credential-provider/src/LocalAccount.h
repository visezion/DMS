#pragma once
// Break-glass local-account names: ".\name" or "<this computer's NetBIOS name>\name". Such a name is NOT sent to the DMS service; Windows
// authenticates the local account itself. Domain-qualified names (DMSLAB\x, x@realm) are never classified as local.
#include <string>

namespace dms {

// Pure. True when `typed` is ".\name" or "<computerName>\name" (prefix compared case-insensitively) with a non-empty `name` that contains no
// backslash, slash or control character. On true, `localUser` receives the name part (original case). Otherwise it is left empty.
bool ClassifyLocalAccount(const std::wstring& typed, const std::wstring& computerName, std::wstring& localUser);

}  // namespace dms
