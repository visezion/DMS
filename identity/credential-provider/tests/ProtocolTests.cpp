#include <windows.h>

#include <cstring>
#include <string>

#include "Json.h"
#include "Protocol.h"
#include "Secure.h"
#include "TestFramework.h"
#include "TileConfig.h"

using namespace dms;

namespace {

std::string FrameBody(const SecureBytes& frame) {
    return std::string(reinterpret_cast<const char*>(frame.data()) + 4, frame.size() - 4);
}

}  // namespace

TEST(Request_frame_has_little_endian_length_and_contract_json) {
    SecureBytes frame(4 + kMaxMessageBytes);
    RequestFields f;
    f.op = Operation::Logon;
    f.username = L"jdoe";
    f.password = L"S3cret!";
    f.requestId = "11111111-2222-3333-4444-555555555555";
    f.sessionId = 1;
    f.usage = "CPUS_LOGON";
    CHECK(BuildRequestFrame(f, frame));

    uint32_t length = 0;
    CHECK(ParseFrameLength(frame.data(), length));
    CHECK_EQ(static_cast<size_t>(length), frame.size() - 4);

    JsonValue json;
    CHECK(ParseJson(FrameBody(frame), json));
    CHECK_EQ(json.GetInt("v"), 1);
    CHECK_EQ(json.GetString("op"), std::string("logon"));
    CHECK_EQ(json.GetString("username"), std::string("jdoe"));
    CHECK_EQ(json.GetString("password"), std::string("S3cret!"));
    CHECK_EQ(json.GetString("request_id"), std::string("11111111-2222-3333-4444-555555555555"));
    CHECK(json.Find("new_password") == nullptr);
    const JsonValue* client = json.Find("client");
    CHECK(client != nullptr);
    CHECK_EQ(client->GetInt("session_id"), 1);
    CHECK_EQ(client->GetString("usage"), std::string("CPUS_LOGON"));
}

TEST(Request_escapes_special_characters_and_encodes_utf8) {
    SecureBytes frame(4 + kMaxMessageBytes);
    RequestFields f;
    f.op = Operation::ChangePassword;
    f.username = L"a\"b";
    f.password = L"p\\w\n\t\x01 \u00e9\u20ac";
    f.newPassword = L"n\U0001F600";  // surrogate pair
    f.requestId = "rid";
    f.usage = "CPUS_CHANGE_PASSWORD";
    CHECK(BuildRequestFrame(f, frame));

    JsonValue json;
    CHECK(ParseJson(FrameBody(frame), json));
    CHECK_EQ(json.GetString("op"), std::string("change_password"));
    CHECK_EQ(json.GetString("username"), std::string("a\"b"));
    CHECK_EQ(Utf8ToWide(json.GetString("password")), std::wstring(f.password));
    CHECK_EQ(Utf8ToWide(json.GetString("new_password")), std::wstring(f.newPassword));
}

TEST(Request_rejects_invalid_input) {
    SecureBytes frame(4 + kMaxMessageBytes);
    RequestFields f;
    f.requestId = "rid";
    f.usage = "x";
    f.username = L"";
    f.password = L"x";
    CHECK(!BuildRequestFrame(f, frame));  // empty user

    f.username = L"u";
    wchar_t lone[] = {0xD800, L'x', 0};
    f.password = lone;
    CHECK(!BuildRequestFrame(f, frame));  // lone surrogate
    CHECK_EQ(frame.size(), static_cast<size_t>(0));

    std::wstring tooLong(kMaxFieldChars + 1, L'a');
    f.password = tooLong.c_str();
    CHECK(!BuildRequestFrame(f, frame));

    SecureBytes small(100);
    f.password = L"x";
    CHECK(!BuildRequestFrame(f, small));
}

TEST(Largest_allowed_password_with_escapes_fits_in_16KiB) {
    SecureBytes frame(4 + kMaxMessageBytes);
    std::wstring worst(kMaxFieldChars, L'\x01');  // every character becomes a 6-byte \u0001 escape
    RequestFields f;
    f.op = Operation::ChangePassword;
    f.username = L"user";
    f.password = worst.c_str();
    f.newPassword = worst.c_str();
    f.requestId = "11111111-2222-3333-4444-555555555555";
    f.usage = "CPUS_CHANGE_PASSWORD";
    bool built = BuildRequestFrame(f, frame);
    // 2 x 1024 x 6 = 12288 bytes of escapes plus a few hundred of fixed text: must fit.
    CHECK(built);
    if (built) CHECK(frame.size() - 4 <= kMaxMessageBytes);
}

TEST(Frame_length_validation) {
    uint8_t header[4];
    uint32_t length = 0;
    WriteFrameLength(0x01020304, header);
    CHECK_EQ(static_cast<int>(header[0]), 4);
    CHECK_EQ(static_cast<int>(header[3]), 1);
    CHECK(!ParseFrameLength(header, length));  // above 16 KiB
    WriteFrameLength(0, header);
    CHECK(!ParseFrameLength(header, length));
    WriteFrameLength(kMaxMessageBytes, header);
    CHECK(ParseFrameLength(header, length));
    CHECK_EQ(length, kMaxMessageBytes);
    WriteFrameLength(kMaxMessageBytes + 1, header);
    CHECK(!ParseFrameLength(header, length));
}

TEST(Secure_buffers_are_wiped) {
    SecretW<16> secret;
    CHECK(secret.Set(L"hunter2"));
    CHECK_EQ(secret.size(), static_cast<size_t>(7));
    const wchar_t* raw = secret.c_str();
    secret.Wipe();
    bool allZero = true;
    for (int i = 0; i < 16; ++i) allZero = allZero && raw[i] == 0;
    CHECK(allZero);
    CHECK(!secret.Set(L"01234567890123456"));  // 17 chars > capacity 16
    CHECK(secret.empty());

    SecureBytes bytes(32);
    bytes.Append("abc", 3);
    const uint8_t* data = bytes.data();
    bytes.Wipe();
    CHECK(data[0] == 0 && data[1] == 0 && data[2] == 0);
    CHECK_EQ(bytes.size(), static_cast<size_t>(0));
}

TEST(Response_parsing_ok_with_logon_identity) {
    ServiceResponse r;
    std::string body =
        "{\"v\":1,\"request_id\":\"rid\",\"result\":\"ok\",\"message\":\"Signing in.\","
        "\"logon\":{\"domain\":\"DMSLAB\",\"username\":\"jdoe\",\"upn\":\"jdoe@dmslab.example\"},"
        "\"timings_ms\":{\"service\":12,\"bridge\":140}}";
    CHECK(ParseResponse(body, r));
    CHECK(r.result == Result::Ok);
    CHECK_EQ(r.requestId, std::string("rid"));
    CHECK_EQ(r.domain, std::wstring(L"DMSLAB"));
    CHECK_EQ(r.username, std::wstring(L"jdoe"));
    CHECK_EQ(r.upn, std::wstring(L"jdoe@dmslab.example"));
    CHECK_EQ(r.serviceMs, static_cast<int64_t>(12));
    CHECK_EQ(r.bridgeMs, static_cast<int64_t>(140));
}

TEST(Response_parsing_every_result_value) {
    const char* names[] = {"ok", "denied", "locked", "disabled", "expired", "must_change", "unavailable", "error"};
    Result expected[] = {Result::Ok, Result::Denied, Result::Locked, Result::Disabled, Result::Expired, Result::MustChange, Result::Unavailable, Result::Error};
    for (int i = 0; i < 8; ++i) {
        ServiceResponse r;
        std::string body = std::string("{\"v\":1,\"request_id\":\"x\",\"result\":\"") + names[i] + "\"}";
        CHECK(ParseResponse(body, r));
        CHECK(r.result == expected[i]);
    }
}

TEST(Response_parsing_rejects_bad_documents) {
    ServiceResponse r;
    CHECK(!ParseResponse("", r));
    CHECK(!ParseResponse("not json", r));
    CHECK(!ParseResponse("[]", r));
    CHECK(!ParseResponse("{\"v\":2,\"result\":\"ok\"}", r));
    CHECK(!ParseResponse("{\"v\":1,\"result\":\"granted\"}", r));
    CHECK(!ParseResponse("{\"v\":1}", r));
    CHECK(!ParseResponse("{\"v\":1,\"result\":\"ok\"", r));
    CHECK(!ParseResponse("{\"v\":1,\"result\":\"ok\"} trailing", r));
    std::string deep(40, '[');
    CHECK(!ParseResponse(deep, r));
    std::string huge = "{\"v\":1,\"result\":\"ok\",\"message\":\"" + std::string(70000, 'a') + "\"}";
    CHECK(!ParseResponse(huge, r));
}

TEST(Json_unicode_escapes) {
    JsonValue v;
    CHECK(ParseJson("{\"a\":\"\\u00e9\\ud83d\\ude00\\n\"}", v));
    CHECK_EQ(Utf8ToWide(v.GetString("a")), std::wstring(L"\u00e9\U0001F600\n"));
    CHECK(!ParseJson("{\"a\":\"\\ud83d\"}", v));  // lone high surrogate
    CHECK(!ParseJson("{\"a\":\"\\udc00\"}", v));  // lone low surrogate
}

TEST(Tile_texts_use_config_and_safe_defaults) {
    TileTexts defaults = ParseTileTexts("");
    CHECK_EQ(defaults.label, std::wstring(L"University sign-in"));
    CHECK(!defaults.help.empty());

    TileTexts custom = ParseTileTexts("{\"tile_label\":\"Campus login\",\"tile_help\":\"Use your staff ID.\"}");
    CHECK_EQ(custom.label, std::wstring(L"Campus login"));
    CHECK_EQ(custom.help, std::wstring(L"Use your staff ID."));

    TileTexts wrongType = ParseTileTexts("{\"tile_label\":5,\"tile_help\":\"\"}");
    CHECK_EQ(wrongType.label, defaults.label);
    CHECK_EQ(wrongType.help, defaults.help);

    TileTexts longText = ParseTileTexts("{\"tile_label\":\"" + std::string(500, 'x') + "\"}");
    CHECK_EQ(longText.label.size(), static_cast<size_t>(80));

    TileTexts control = ParseTileTexts("{\"tile_label\":\"A\\u0001B\"}");
    CHECK_EQ(control.label, std::wstring(L"AB"));
}
