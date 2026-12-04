#include <string>

#include "FilterRules.h"
#include "TestFramework.h"
#include "TileConfig.h"

using namespace dms;

namespace {

const GUID kOurs = {0x7d0a5f3e, 0x3c1b, 0x4b5f, {0x9e, 0x2a, 0x6d, 0x1c, 0x8b, 0x4a, 0x2f, 0x10}};
const GUID kPassword = {0x6f45dc1e, 0x5384, 0x457a, {0xbc, 0x13, 0x2c, 0xd8, 0x1b, 0x0d, 0x28, 0xed}};
const GUID kPin = {0xcb82ea12, 0x0486, 0x4f38, {0x9c, 0x4e, 0x4f, 0x55, 0xb0, 0xb9, 0xe3, 0xde}};
const GUID kSmartcard = {0x1b283861, 0x754f, 0x4022, {0xad, 0x47, 0xa5, 0xea, 0xaa, 0x61, 0x8b, 0xcd}};

// Runs the rule on {password, ours, pin, smartcard}; returns whether it filtered. allow[] receives the flags.
bool Run(CREDENTIAL_PROVIDER_USAGE_SCENARIO usage, bool remote, bool safe, bool only, BOOL (&allow)[4]) {
    const GUID list[4] = {kPassword, kOurs, kPin, kSmartcard};
    for (BOOL& a : allow) a = FALSE;  // the function must overwrite
    return ComputeFilterAllow(usage, remote, safe, only, list, 4, kOurs, allow);
}

bool OnlyOursAllowed(const BOOL (&allow)[4]) { return !allow[0] && allow[1] && !allow[2] && !allow[3]; }
bool AllAllowed(const BOOL (&allow)[4]) { return allow[0] && allow[1] && allow[2] && allow[3]; }

}  // namespace

TEST(Filter_university_only_hides_other_providers_on_the_three_screens) {
    for (CREDENTIAL_PROVIDER_USAGE_SCENARIO usage : {CPUS_LOGON, CPUS_UNLOCK_WORKSTATION, CPUS_CHANGE_PASSWORD}) {
        BOOL allow[4];
        CHECK(Run(usage, false, false, true, allow));
        CHECK(OnlyOursAllowed(allow));
    }
}

TEST(Filter_off_allows_everything) {
    for (CREDENTIAL_PROVIDER_USAGE_SCENARIO usage : {CPUS_LOGON, CPUS_UNLOCK_WORKSTATION, CPUS_CHANGE_PASSWORD}) {
        BOOL allow[4];
        CHECK(!Run(usage, false, false, false, allow));
        CHECK(AllAllowed(allow));
    }
}

TEST(Filter_never_touches_credui_or_other_usages) {
    for (CREDENTIAL_PROVIDER_USAGE_SCENARIO usage : {CPUS_CREDUI, CPUS_PLAP, CPUS_INVALID}) {
        BOOL allow[4];
        CHECK(!Run(usage, false, false, true, allow));
        CHECK(AllAllowed(allow));
    }
    CHECK(!IsFilteredUsage(CPUS_CREDUI));
    CHECK(IsFilteredUsage(CPUS_LOGON));
}

TEST(Filter_does_nothing_in_remote_session) {
    BOOL allow[4];
    CHECK(!Run(CPUS_LOGON, true, false, true, allow));
    CHECK(AllAllowed(allow));
}

TEST(Filter_does_nothing_in_safe_mode) {
    BOOL allow[4];
    CHECK(!Run(CPUS_UNLOCK_WORKSTATION, false, true, true, allow));
    CHECK(AllAllowed(allow));
}

TEST(Filter_never_empties_the_screen_when_our_provider_is_missing) {
    const GUID list[3] = {kPassword, kPin, kSmartcard};
    BOOL allow[3] = {FALSE, FALSE, FALSE};
    CHECK(!ComputeFilterAllow(CPUS_LOGON, false, false, true, list, 3, kOurs, allow));
    CHECK(allow[0] && allow[1] && allow[2]);
}

TEST(Filter_handles_empty_and_null_input) {
    BOOL allow[1] = {FALSE};
    CHECK(!ComputeFilterAllow(CPUS_LOGON, false, false, true, nullptr, 0, kOurs, allow));
    CHECK(!ComputeFilterAllow(CPUS_LOGON, false, false, true, &kPassword, 1, kOurs, nullptr));
    CHECK(ComputeFilterAllow(CPUS_LOGON, false, false, true, &kOurs, 1, kOurs, allow));  // only ours: filtered, ours allowed
    CHECK(allow[0]);
}

// Lab regression (CIU): tile 0.1.0 always asked to be the default, so LogonUI opened on it and the local user's own sign-in was out of sight.
TEST(Tile_is_preselected_only_in_university_only_mode) {
    CHECK_EQ(DefaultCredentialIndex(true, true), static_cast<DWORD>(0));
    CHECK_EQ(DefaultCredentialIndex(true, false), static_cast<DWORD>(CREDENTIAL_PROVIDER_NO_DEFAULT));
    CHECK_EQ(DefaultCredentialIndex(false, true), static_cast<DWORD>(CREDENTIAL_PROVIDER_NO_DEFAULT));
    CHECK_EQ(DefaultCredentialIndex(false, false), static_cast<DWORD>(CREDENTIAL_PROVIDER_NO_DEFAULT));
}

TEST(Config_university_only_parsing) {
    CHECK(!ParseTileTexts("").universityOnly);
    CHECK(!ParseTileTexts("{}").universityOnly);
    CHECK(!ParseTileTexts("not json").universityOnly);
    CHECK(ParseTileTexts("{\"university_only\":true}").universityOnly);
    CHECK(ParseTileTexts("{\"tile_label\":\"X\",\"university_only\":true}").universityOnly);
    CHECK(!ParseTileTexts("{\"university_only\":false}").universityOnly);
    CHECK(!ParseTileTexts("{\"university_only\":\"true\"}").universityOnly);
    CHECK(!ParseTileTexts("{\"university_only\":1}").universityOnly);
    CHECK(!ParseTileTexts("{\"university_only\":null}").universityOnly);
    CHECK(!ParseTileTexts("[true]").universityOnly);
    // The other keys are unaffected.
    TileTexts t = ParseTileTexts("{\"tile_label\":\"Campus\",\"university_only\":true}");
    CHECK(t.label == L"Campus");
}
