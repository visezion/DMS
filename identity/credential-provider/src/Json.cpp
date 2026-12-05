#include "Json.h"

#include <cstdlib>

namespace dms {

namespace {

class Parser {
public:
    explicit Parser(const std::string& t) : t_(t) {}

    bool Parse(JsonValue& out) {
        SkipWs();
        if (!ParseValue(out, 0)) return false;
        SkipWs();
        return pos_ == t_.size();
    }

private:
    const std::string& t_;
    size_t pos_ = 0;

    bool End() const { return pos_ >= t_.size(); }
    char Peek() const { return t_[pos_]; }
    void SkipWs() {
        while (!End() && (Peek() == ' ' || Peek() == '\t' || Peek() == '\r' || Peek() == '\n')) ++pos_;
    }
    bool Lit(const char* word) {
        size_t n = 0;
        while (word[n]) ++n;
        if (t_.compare(pos_, n, word) != 0) return false;
        pos_ += n;
        return true;
    }

    bool ParseValue(JsonValue& v, int depth) {
        if (depth > 8 || End()) return false;
        char c = Peek();
        if (c == '{') return ParseObject(v, depth);
        if (c == '[') return ParseArray(v, depth);
        if (c == '"') { v.type = JsonValue::Type::String; return ParseString(v.string); }
        if (c == 't') { v.type = JsonValue::Type::Bool; v.boolean = true; return Lit("true"); }
        if (c == 'f') { v.type = JsonValue::Type::Bool; v.boolean = false; return Lit("false"); }
        if (c == 'n') { v.type = JsonValue::Type::Null; return Lit("null"); }
        return ParseNumber(v);
    }

    bool ParseNumber(JsonValue& v) {
        size_t start = pos_;
        if (!End() && Peek() == '-') ++pos_;
        bool digits = false;
        while (!End() && ((Peek() >= '0' && Peek() <= '9') || Peek() == '.' || Peek() == 'e' || Peek() == 'E' || Peek() == '+' || Peek() == '-')) {
            if (Peek() >= '0' && Peek() <= '9') digits = true;
            ++pos_;
        }
        if (!digits) return false;
        std::string token = t_.substr(start, pos_ - start);
        char* end = nullptr;
        v.number = std::strtod(token.c_str(), &end);
        v.type = JsonValue::Type::Number;
        return end && *end == '\0';
    }

    static void AppendUtf8(uint32_t cp, std::string& out) {
        if (cp < 0x80) {
            out.push_back(static_cast<char>(cp));
        } else if (cp < 0x800) {
            out.push_back(static_cast<char>(0xC0 | (cp >> 6)));
            out.push_back(static_cast<char>(0x80 | (cp & 0x3F)));
        } else if (cp < 0x10000) {
            out.push_back(static_cast<char>(0xE0 | (cp >> 12)));
            out.push_back(static_cast<char>(0x80 | ((cp >> 6) & 0x3F)));
            out.push_back(static_cast<char>(0x80 | (cp & 0x3F)));
        } else {
            out.push_back(static_cast<char>(0xF0 | (cp >> 18)));
            out.push_back(static_cast<char>(0x80 | ((cp >> 12) & 0x3F)));
            out.push_back(static_cast<char>(0x80 | ((cp >> 6) & 0x3F)));
            out.push_back(static_cast<char>(0x80 | (cp & 0x3F)));
        }
    }

    bool Hex4(uint32_t& value) {
        if (pos_ + 4 > t_.size()) return false;
        value = 0;
        for (int i = 0; i < 4; ++i) {
            char c = t_[pos_ + i];
            value <<= 4;
            if (c >= '0' && c <= '9') value |= static_cast<uint32_t>(c - '0');
            else if (c >= 'a' && c <= 'f') value |= static_cast<uint32_t>(c - 'a' + 10);
            else if (c >= 'A' && c <= 'F') value |= static_cast<uint32_t>(c - 'A' + 10);
            else return false;
        }
        pos_ += 4;
        return true;
    }

    bool ParseString(std::string& out) {
        out.clear();
        if (End() || Peek() != '"') return false;
        ++pos_;
        while (!End()) {
            unsigned char c = static_cast<unsigned char>(Peek());
            ++pos_;
            if (c == '"') return true;
            if (c < 0x20) return false;
            if (c != '\\') { out.push_back(static_cast<char>(c)); continue; }
            if (End()) return false;
            char e = Peek();
            ++pos_;
            switch (e) {
                case '"': out.push_back('"'); break;
                case '\\': out.push_back('\\'); break;
                case '/': out.push_back('/'); break;
                case 'b': out.push_back('\b'); break;
                case 'f': out.push_back('\f'); break;
                case 'n': out.push_back('\n'); break;
                case 'r': out.push_back('\r'); break;
                case 't': out.push_back('\t'); break;
                case 'u': {
                    uint32_t cp = 0;
                    if (!Hex4(cp)) return false;
                    if (cp >= 0xD800 && cp <= 0xDBFF) {
                        if (pos_ + 2 > t_.size() || t_[pos_] != '\\' || t_[pos_ + 1] != 'u') return false;
                        pos_ += 2;
                        uint32_t low = 0;
                        if (!Hex4(low) || low < 0xDC00 || low > 0xDFFF) return false;
                        cp = 0x10000 + ((cp - 0xD800) << 10) + (low - 0xDC00);
                    } else if (cp >= 0xDC00 && cp <= 0xDFFF) {
                        return false;
                    }
                    AppendUtf8(cp, out);
                    break;
                }
                default: return false;
            }
        }
        return false;  // unterminated
    }

    bool ParseArray(JsonValue& v, int depth) {
        v.type = JsonValue::Type::Array;
        ++pos_;
        SkipWs();
        if (!End() && Peek() == ']') { ++pos_; return true; }
        for (;;) {
            JsonValue item;
            SkipWs();
            if (!ParseValue(item, depth + 1)) return false;
            if (v.array.size() >= 256) return false;
            v.array.push_back(std::move(item));
            SkipWs();
            if (End()) return false;
            if (Peek() == ',') { ++pos_; continue; }
            if (Peek() == ']') { ++pos_; return true; }
            return false;
        }
    }

    bool ParseObject(JsonValue& v, int depth) {
        v.type = JsonValue::Type::Object;
        ++pos_;
        SkipWs();
        if (!End() && Peek() == '}') { ++pos_; return true; }
        for (;;) {
            SkipWs();
            std::string key;
            if (!ParseString(key)) return false;
            SkipWs();
            if (End() || Peek() != ':') return false;
            ++pos_;
            SkipWs();
            JsonValue item;
            if (!ParseValue(item, depth + 1)) return false;
            if (v.object.size() >= 64) return false;
            v.object[key] = std::move(item);
            SkipWs();
            if (End()) return false;
            if (Peek() == ',') { ++pos_; continue; }
            if (Peek() == '}') { ++pos_; return true; }
            return false;
        }
    }
};

}  // namespace

bool ParseJson(const std::string& text, JsonValue& out) {
    out = JsonValue();
    if (text.empty() || text.size() > kJsonMaxBytes) return false;
    Parser parser(text);
    if (!parser.Parse(out)) {
        out = JsonValue();
        return false;
    }
    return true;
}

void JsonEscapeAppend(const char* s, size_t n, std::string& out) {
    static const char* hex = "0123456789abcdef";
    for (size_t i = 0; i < n; ++i) {
        unsigned char c = static_cast<unsigned char>(s[i]);
        switch (c) {
            case '"': out += "\\\""; break;
            case '\\': out += "\\\\"; break;
            case '\n': out += "\\n"; break;
            case '\r': out += "\\r"; break;
            case '\t': out += "\\t"; break;
            default:
                if (c < 0x20) {
                    out += "\\u00";
                    out.push_back(hex[c >> 4]);
                    out.push_back(hex[c & 0xF]);
                } else {
                    out.push_back(static_cast<char>(c));
                }
        }
    }
}

}  // namespace dms
