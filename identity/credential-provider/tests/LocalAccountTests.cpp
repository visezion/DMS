#include <string>

#include "LocalAccount.h"
#include "TestFramework.h"

using namespace dms;

TEST(Local_dot_prefix_is_local) {
    std::wstring user;
    CHECK(ClassifyLocalAccount(L".\\admin", L"LABPC01", user));
    CHECK(user == L"admin");
    CHECK(ClassifyLocalAccount(L".\\Jane Doe", L"LABPC01", user));
    CHECK(user == L"Jane Doe");
}

TEST(Local_computer_name_prefix_is_local_case_insensitive) {
    std::wstring user;
    CHECK(ClassifyLocalAccount(L"LABPC01\\Admin", L"LABPC01", user));
    CHECK(user == L"Admin");
    CHECK(ClassifyLocalAccount(L"labpc01\\Admin", L"LABPC01", user));
    CHECK(user == L"Admin");
    CHECK(ClassifyLocalAccount(L"LabPc01\\x", L"labpc01", user));
}

TEST(Local_domain_and_upn_names_are_not_local) {
    std::wstring user = L"stale";
    CHECK(!ClassifyLocalAccount(L"DMSLAB\\jane", L"LABPC01", user));
    CHECK(user.empty());
    CHECK(!ClassifyLocalAccount(L"jane@dms.example", L"LABPC01", user));
    CHECK(!ClassifyLocalAccount(L"jane", L"LABPC01", user));
    CHECK(!ClassifyLocalAccount(L"LABPC01X\\jane", L"LABPC01", user));
    CHECK(!ClassifyLocalAccount(L"LABPC0\\jane", L"LABPC01", user));
    CHECK(!ClassifyLocalAccount(L"..\\jane", L"LABPC01", user));
}

TEST(Local_malformed_names_are_rejected) {
    std::wstring user;
    CHECK(!ClassifyLocalAccount(L"", L"LABPC01", user));
    CHECK(!ClassifyLocalAccount(L".\\", L"LABPC01", user));
    CHECK(!ClassifyLocalAccount(L"\\admin", L"LABPC01", user));
    CHECK(!ClassifyLocalAccount(L".\\a\\b", L"LABPC01", user));
    CHECK(!ClassifyLocalAccount(L".\\a/b", L"LABPC01", user));
    CHECK(!ClassifyLocalAccount(L".\\a\tb", L"LABPC01", user));
    CHECK(user.empty());
}

TEST(Local_unknown_computer_name_only_allows_dot) {
    std::wstring user;
    CHECK(!ClassifyLocalAccount(L"LABPC01\\admin", L"", user));
    CHECK(ClassifyLocalAccount(L".\\admin", L"", user));
}
