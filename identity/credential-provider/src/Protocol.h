#pragma once
// Contract section 2: the tile <-> DmsLogonService messages and their framing (4-byte little-endian length + UTF-8 JSON, max 16 KiB).
// Pure functions, no COM, no I/O: unit-tested without LogonUI.
#include <cstdint>
#include <string>

#include "Secure.h"

namespace dms {

constexpr uint32_t kMaxMessageBytes = 16 * 1024;
constexpr size_t kMaxFieldChars = 1024;   // password limit enforced on both sides
constexpr size_t kMaxNameChars = 256;

enum class Operation { Logon, Unlock, ChangePassword };

const char* OperationName(Operation op);

struct RequestFields {
    Operation op = Operation::Logon;
    const wchar_t* username = L"";
    const wchar_t* password = L"";       // for ChangePassword: the old password
    const wchar_t* newPassword = nullptr;  // ChangePassword only
    const char* requestId = "";          // ASCII, no quoting needed beyond escaping
    uint32_t sessionId = 0;
    const char* usage = "";              // e.g. CPUS_LOGON
};

// Builds [4-byte LE length][JSON] into `out` (capacity must be at least 4 + kMaxMessageBytes). Returns false when something does not fit or
// the text is not valid UTF-16. The JSON is written straight into the secure buffer: no intermediate string holds the password.
bool BuildRequestFrame(const RequestFields& fields, SecureBytes& out);

// Validates a received 4-byte header. Returns false when the length is 0 or above kMaxMessageBytes.
bool ParseFrameLength(const uint8_t header[4], uint32_t& length);
void WriteFrameLength(uint32_t length, uint8_t header[4]);

enum class Result { Ok, Denied, Locked, Disabled, Expired, MustChange, Unavailable, Error, Unknown };

struct ServiceResponse {
    int version = 0;
    std::string requestId;
    Result result = Result::Unknown;
    std::string message;  // UTF-8, as sent
    std::wstring domain;
    std::wstring username;
    std::wstring upn;
    int64_t serviceMs = 0;
    int64_t bridgeMs = -1;
};

// Parses and validates a response body. Returns false for malformed JSON, version != 1 or an unknown result.
bool ParseResponse(const std::string& body, ServiceResponse& out);

std::wstring Utf8ToWide(const std::string& s);
std::string WideToUtf8(const std::wstring& s);

}  // namespace dms
