#include "Protocol.h"

#include "Json.h"

namespace dms {

const char* OperationName(Operation op) {
    switch (op) {
        case Operation::Logon: return "logon";
        case Operation::Unlock: return "unlock";
        case Operation::ChangePassword: return "change_password";
    }
    return "logon";
}

namespace {

bool AppendLiteral(SecureBytes& out, const char* text) {
    size_t n = 0;
    while (text[n]) ++n;
    return out.Append(text, n);
}

// Appends the UTF-16 text as a JSON string literal (with quotes), encoding UTF-8 and escaping on the fly.
bool AppendJsonWide(SecureBytes& out, const wchar_t* text) {
    static const char* hex = "0123456789abcdef";
    if (!out.AppendChar('"')) return false;
    for (const wchar_t* p = text; *p; ++p) {
        uint32_t cp = static_cast<uint16_t>(*p);
        if (cp >= 0xD800 && cp <= 0xDBFF) {
            uint32_t low = static_cast<uint16_t>(p[1]);
            if (low < 0xDC00 || low > 0xDFFF) return false;  // lone surrogate
            cp = 0x10000 + ((cp - 0xD800) << 10) + (low - 0xDC00);
            ++p;
        } else if (cp >= 0xDC00 && cp <= 0xDFFF) {
            return false;
        }

        bool ok = true;
        if (cp == '"') ok = AppendLiteral(out, "\\\"");
        else if (cp == '\\') ok = AppendLiteral(out, "\\\\");
        else if (cp == '\n') ok = AppendLiteral(out, "\\n");
        else if (cp == '\r') ok = AppendLiteral(out, "\\r");
        else if (cp == '\t') ok = AppendLiteral(out, "\\t");
        else if (cp < 0x20) {
            char esc[6] = {'\\', 'u', '0', '0', hex[cp >> 4], hex[cp & 0xF]};
            ok = out.Append(esc, 6);
        } else if (cp < 0x80) {
            ok = out.AppendChar(static_cast<char>(cp));
        } else if (cp < 0x800) {
            char b[2] = {static_cast<char>(0xC0 | (cp >> 6)), static_cast<char>(0x80 | (cp & 0x3F))};
            ok = out.Append(b, 2);
        } else if (cp < 0x10000) {
            char b[3] = {static_cast<char>(0xE0 | (cp >> 12)), static_cast<char>(0x80 | ((cp >> 6) & 0x3F)), static_cast<char>(0x80 | (cp & 0x3F))};
            ok = out.Append(b, 3);
        } else {
            char b[4] = {static_cast<char>(0xF0 | (cp >> 18)), static_cast<char>(0x80 | ((cp >> 12) & 0x3F)),
                         static_cast<char>(0x80 | ((cp >> 6) & 0x3F)), static_cast<char>(0x80 | (cp & 0x3F))};
            ok = out.Append(b, 4);
        }
        if (!ok) return false;
    }
    return out.AppendChar('"');
}

bool AppendJsonAscii(SecureBytes& out, const char* text) {
    std::string escaped;
    JsonEscapeAppend(text, std::char_traits<char>::length(text), escaped);
    return out.AppendChar('"') && out.Append(escaped.data(), escaped.size()) && out.AppendChar('"');
}

size_t WideLen(const wchar_t* s) {
    size_t n = 0;
    while (s[n]) ++n;
    return n;
}

}  // namespace

void WriteFrameLength(uint32_t length, uint8_t header[4]) {
    header[0] = static_cast<uint8_t>(length & 0xFF);
    header[1] = static_cast<uint8_t>((length >> 8) & 0xFF);
    header[2] = static_cast<uint8_t>((length >> 16) & 0xFF);
    header[3] = static_cast<uint8_t>((length >> 24) & 0xFF);
}

bool ParseFrameLength(const uint8_t header[4], uint32_t& length) {
    length = static_cast<uint32_t>(header[0]) | (static_cast<uint32_t>(header[1]) << 8) | (static_cast<uint32_t>(header[2]) << 16) |
             (static_cast<uint32_t>(header[3]) << 24);
    return length != 0 && length <= kMaxMessageBytes;
}

bool BuildRequestFrame(const RequestFields& f, SecureBytes& out) {
    out.Wipe();
    if (!out.ok() || out.capacity() < 4 + kMaxMessageBytes) return false;
    if (!f.username || !f.password || WideLen(f.username) == 0 || WideLen(f.username) > kMaxNameChars) return false;
    if (WideLen(f.password) > kMaxFieldChars || (f.newPassword && WideLen(f.newPassword) > kMaxFieldChars)) return false;

    uint8_t placeholder[4] = {0, 0, 0, 0};
    bool ok = out.Append(placeholder, 4);
    ok = ok && AppendLiteral(out, "{\"v\":1,\"op\":") && AppendJsonAscii(out, OperationName(f.op));
    ok = ok && AppendLiteral(out, ",\"username\":") && AppendJsonWide(out, f.username);
    ok = ok && AppendLiteral(out, ",\"password\":") && AppendJsonWide(out, f.password);
    if (f.op == Operation::ChangePassword) {
        ok = ok && AppendLiteral(out, ",\"new_password\":") && AppendJsonWide(out, f.newPassword ? f.newPassword : L"");
    }
    ok = ok && AppendLiteral(out, ",\"request_id\":") && AppendJsonAscii(out, f.requestId);
    char session[16];
    int n = wsprintfA(session, "%u", static_cast<unsigned>(f.sessionId));
    ok = ok && AppendLiteral(out, ",\"client\":{\"session_id\":") && out.Append(session, static_cast<size_t>(n));
    ok = ok && AppendLiteral(out, ",\"usage\":") && AppendJsonAscii(out, f.usage) && AppendLiteral(out, "}}");

    size_t body = out.size() - 4;
    if (!ok || body == 0 || body > kMaxMessageBytes) {
        out.Wipe();
        return false;
    }
    WriteFrameLength(static_cast<uint32_t>(body), out.mutable_data());
    return true;
}

std::wstring Utf8ToWide(const std::string& s) {
    if (s.empty()) return std::wstring();
    int n = MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, s.data(), static_cast<int>(s.size()), nullptr, 0);
    if (n <= 0) return std::wstring();
    std::wstring w(static_cast<size_t>(n), L'\0');
    MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, s.data(), static_cast<int>(s.size()), &w[0], n);
    return w;
}

std::string WideToUtf8(const std::wstring& s) {
    if (s.empty()) return std::string();
    int n = WideCharToMultiByte(CP_UTF8, 0, s.data(), static_cast<int>(s.size()), nullptr, 0, nullptr, nullptr);
    if (n <= 0) return std::string();
    std::string r(static_cast<size_t>(n), '\0');
    WideCharToMultiByte(CP_UTF8, 0, s.data(), static_cast<int>(s.size()), &r[0], n, nullptr, nullptr);
    return r;
}

bool ParseResponse(const std::string& body, ServiceResponse& out) {
    out = ServiceResponse();
    JsonValue root;
    if (!ParseJson(body, root) || root.type != JsonValue::Type::Object) return false;
    if (root.GetInt("v", 0) != 1) return false;

    struct Entry { const char* name; Result value; };
    static const Entry kResults[] = {
        {"ok", Result::Ok}, {"denied", Result::Denied}, {"locked", Result::Locked}, {"disabled", Result::Disabled},
        {"expired", Result::Expired}, {"must_change", Result::MustChange}, {"unavailable", Result::Unavailable}, {"error", Result::Error},
    };
    std::string result = root.GetString("result");
    out.result = Result::Unknown;
    for (const Entry& e : kResults) {
        if (result == e.name) out.result = e.value;
    }
    if (out.result == Result::Unknown) return false;

    out.version = 1;
    out.requestId = root.GetString("request_id");
    out.message = root.GetString("message");
    if (const JsonValue* logon = root.Find("logon")) {
        if (logon->type == JsonValue::Type::Object) {
            out.domain = Utf8ToWide(logon->GetString("domain"));
            out.username = Utf8ToWide(logon->GetString("username"));
            out.upn = Utf8ToWide(logon->GetString("upn"));
        }
    }
    if (const JsonValue* timings = root.Find("timings_ms")) {
        out.serviceMs = timings->GetInt("service", 0);
        out.bridgeMs = timings->GetInt("bridge", -1);
    }
    return true;
}

}  // namespace dms
