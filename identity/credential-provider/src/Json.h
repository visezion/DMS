#pragma once
// A deliberately tiny JSON reader for two small, non-secret documents: the service response and %ProgramData%\DMS\Identity\config.json.
// Limits: input <= 64 KiB, nesting depth <= 8. No exceptions are thrown; malformed input returns false.
#include <cstdint>
#include <map>
#include <string>
#include <vector>

namespace dms {

struct JsonValue {
    enum class Type { Null, Bool, Number, String, Array, Object };
    Type type = Type::Null;
    bool boolean = false;
    double number = 0;
    std::string string;  // UTF-8
    std::vector<JsonValue> array;
    std::map<std::string, JsonValue> object;

    const JsonValue* Find(const std::string& key) const {
        if (type != Type::Object) return nullptr;
        auto it = object.find(key);
        return it == object.end() ? nullptr : &it->second;
    }
    // Typed accessors with fallbacks.
    std::string GetString(const std::string& key, const std::string& fallback = std::string()) const {
        const JsonValue* v = Find(key);
        return (v && v->type == Type::String) ? v->string : fallback;
    }
    int64_t GetInt(const std::string& key, int64_t fallback = 0) const {
        const JsonValue* v = Find(key);
        return (v && v->type == Type::Number) ? static_cast<int64_t>(v->number) : fallback;
    }
};

constexpr size_t kJsonMaxBytes = 64 * 1024;

bool ParseJson(const std::string& text, JsonValue& out);

// Appends s as a JSON string literal body (escapes ", \ and control characters; other UTF-8 bytes pass through).
void JsonEscapeAppend(const char* s, size_t n, std::string& out);

}  // namespace dms
