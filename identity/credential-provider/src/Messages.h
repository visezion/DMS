#pragma once
// Text shown on the tile: service results, transport failures and NTSTATUS values reported back by Winlogon (ReportResult).
#include <cstdint>
#include <string>

#include "Protocol.h"

namespace dms {

enum class Transport { Ok, NotRunning, ServerNotSystem, Timeout, IoError, BadResponse, TooLarge };

// NTSTATUS values we map (declared locally so the pure code needs no ntstatus.h).
constexpr uint32_t kStatusLogonFailure = 0xC000006D;
constexpr uint32_t kStatusWrongPassword = 0xC000006A;
constexpr uint32_t kStatusNoSuchUser = 0xC0000064;
constexpr uint32_t kStatusPasswordRestriction = 0xC000006C;
constexpr uint32_t kStatusAccountRestriction = 0xC000006E;
constexpr uint32_t kStatusInvalidLogonHours = 0xC000006F;
constexpr uint32_t kStatusInvalidWorkstation = 0xC0000070;
constexpr uint32_t kStatusPasswordExpired = 0xC0000071;
constexpr uint32_t kStatusAccountDisabled = 0xC0000072;
constexpr uint32_t kStatusNoLogonServers = 0xC000005E;
constexpr uint32_t kStatusPasswordMustChange = 0xC0000224;
constexpr uint32_t kStatusAccountLockedOut = 0xC0000234;
constexpr uint32_t kStatusAccountExpired = 0xC0000193;
constexpr uint32_t kStatusTimeDifferenceAtDc = 0xC0000133;
constexpr uint32_t kStatusTrustedRelationshipFailure = 0xC000018D;
constexpr uint32_t kStatusTrustedDomainFailure = 0xC000018B;
constexpr uint32_t kStatusNetlogonNotStarted = 0xC0000192;
constexpr uint32_t kStatusDomainControllerNotFound = 0xC0000233;

// Text for a service verdict. A server message is used when it is printable and short, otherwise a built-in sentence.
std::wstring ResultMessage(Result result, const std::string& serverMessage);

// Text for a failure to talk to the service (no password was sent in the NotRunning/ServerNotSystem cases).
std::wstring TransportMessage(Transport failure);

// Friendly text for the NTSTATUS / substatus Winlogon reports after the real logon.
std::wstring NtStatusMessage(uint32_t status, uint32_t substatus);

// Removes control characters and caps the length, so a service answer cannot inject odd text into the UI.
std::wstring SanitizeForDisplay(const std::string& utf8, size_t maxChars);

}  // namespace dms
