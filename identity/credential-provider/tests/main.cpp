#include <cstdio>

#include "TestFramework.h"

int main() {
    int failedCases = 0;
    for (const testfw::Case& c : testfw::Cases()) {
        int before = testfw::Failures();
        try {
            c.body();
        } catch (...) {
            testfw::Fail(__FILE__, __LINE__, "unexpected exception");
        }
        bool ok = testfw::Failures() == before;
        std::printf("[%s] %s\n", ok ? " OK " : "FAIL", c.name);
        if (!ok) ++failedCases;
    }
    std::printf("\n%d test(s), %d failed\n", static_cast<int>(testfw::Cases().size()), failedCases);
    return failedCases == 0 ? 0 : 1;
}
