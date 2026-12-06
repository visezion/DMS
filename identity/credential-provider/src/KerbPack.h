#pragma once
// Packs a KERB_INTERACTIVE_UNLOCK_LOGON for the Negotiate package, in the "serialized" form Winlogon expects: every UNICODE_STRING.Buffer is an
// OFFSET (in bytes, from the start of the structure) rather than a pointer, and the strings follow the structure without terminating NULs.
#include <cstddef>
#include <cstdint>

namespace dms {

enum class LogonKind { Logon, Unlock };

constexpr size_t kMaxPackedStringChars = 1024;

// Size of the buffer needed for the strings given, or 0 when an input is invalid (null, empty domain/user, too long, embedded NUL cannot occur in C strings).
size_t KerbPackedSize(const wchar_t* domain, const wchar_t* user, const wchar_t* password);

// Writes the structure into buffer[0..size). `size` must be >= KerbPackedSize(...). Returns false on any invalid argument.
bool KerbPack(LogonKind kind, const wchar_t* domain, const wchar_t* user, const wchar_t* password, uint8_t* buffer, size_t size);

}  // namespace dms
