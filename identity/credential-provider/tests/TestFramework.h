#pragma once
#pragma warning(disable : 4127)
// A minimal test harness (no external dependency): TEST(name) { CHECK(cond); CHECK_EQ(a, b); }
#include <cstdio>
#include <functional>
#include <string>
#include <vector>

namespace testfw {

struct Case {
    const char* name;
    std::function<void()> body;
};

inline std::vector<Case>& Cases() {
    static std::vector<Case> cases;
    return cases;
}

inline int& Failures() {
    static int failures = 0;
    return failures;
}

struct Registrar {
    Registrar(const char* name, std::function<void()> body) { Cases().push_back({name, std::move(body)}); }
};

inline void Fail(const char* file, int line, const std::string& message) {
    ++Failures();
    std::printf("    FAIL %s:%d  %s\n", file, line, message.c_str());
}

}  // namespace testfw

#define TEST_CONCAT2(a, b) a##b
#define TEST_CONCAT(a, b) TEST_CONCAT2(a, b)
#define TEST(name)                                                                       \
    static void TEST_CONCAT(test_fn_, name)();                                           \
    static testfw::Registrar TEST_CONCAT(test_reg_, name)(#name, TEST_CONCAT(test_fn_, name)); \
    static void TEST_CONCAT(test_fn_, name)()

#define CHECK(cond)                                                       \
    do {                                                                  \
        if (!(cond)) testfw::Fail(__FILE__, __LINE__, "CHECK(" #cond ")"); \
    } while (0)

#define CHECK_EQ(a, b)                                                                     \
    do {                                                                                   \
        if (!((a) == (b))) testfw::Fail(__FILE__, __LINE__, "CHECK_EQ(" #a ", " #b ")");   \
    } while (0)
