#include <string>

#include "Messages.h"
#include "TestFramework.h"

using namespace dms;

TEST(Service_messages_are_shown_for_failures_but_sanitised) {
    CHECK_EQ(ResultMessage(Result::Denied, "Wrong credentials, try again."), std::wstring(L"Wrong credentials, try again."));
    CHECK_EQ(ResultMessage(Result::Denied, "Line1\nLine2\x01"), std::wstring(L"Line1 Line2"));
    std::wstring clipped = ResultMessage(Result::Locked, std::string(500, 'z'));
    CHECK_EQ(clipped.size(), static_cast<size_t>(200));
}

TEST(Built_in_messages_cover_every_result) {
    for (Result r : {Result::Denied, Result::Locked, Result::Disabled, Result::Expired, Result::MustChange, Result::Unavailable, Result::Error, Result::Ok}) {
        CHECK(!ResultMessage(r, "").empty());
    }
    CHECK(ResultMessage(Result::Locked, "") != ResultMessage(Result::Disabled, ""));
}

TEST(Transport_failures_have_distinct_messages) {
    CHECK(TransportMessage(Transport::NotRunning) != TransportMessage(Transport::Timeout));
    CHECK(TransportMessage(Transport::ServerNotSystem) != TransportMessage(Transport::NotRunning));
    CHECK(TransportMessage(Transport::Ok).empty());
    CHECK(!TransportMessage(Transport::BadResponse).empty());
}

TEST(NtStatus_mapping) {
    CHECK_EQ(NtStatusMessage(kStatusLogonFailure, 0), std::wstring(L"The user name or password is incorrect."));
    // STATUS_LOGON_FAILURE refined by the substatus.
    CHECK(NtStatusMessage(kStatusLogonFailure, kStatusAccountDisabled).find(L"disabled") != std::wstring::npos);
    CHECK(NtStatusMessage(kStatusLogonFailure, kStatusAccountLockedOut).find(L"locked") != std::wstring::npos);
    CHECK(NtStatusMessage(kStatusLogonFailure, kStatusPasswordExpired).find(L"changed") != std::wstring::npos);
    CHECK(NtStatusMessage(kStatusLogonFailure, kStatusWrongPassword).find(L"incorrect") != std::wstring::npos);
    CHECK(NtStatusMessage(kStatusNoLogonServers, 0).find(L"domain controller") != std::wstring::npos);
    CHECK(NtStatusMessage(kStatusTrustedRelationshipFailure, 0).find(L"trust") != std::wstring::npos);
    CHECK(NtStatusMessage(kStatusInvalidWorkstation, 0).find(L"computer") != std::wstring::npos);
    CHECK(!NtStatusMessage(0xC0001234, 0).empty());  // unknown codes still get a sentence
}
