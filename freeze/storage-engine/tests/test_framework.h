/*
 * Minimal test framework for the DMS Freeze storage engine harness.
 * No external dependencies.  User mode only (this is NOT kernel code).
 */
#ifndef TEST_FRAMEWORK_H
#define TEST_FRAMEWORK_H

#include <stddef.h>
#include <stdint.h>
#include <stdio.h>

#include "dmsfz_types.h"

#ifdef __cplusplus
extern "C" {
#endif

typedef void (*tf_fn)(void);

/* Registration (each test file exposes a register_*_tests() function). */
void tf_register(const char *name, tf_fn fn);
#define TF_REGISTER(fn) tf_register(#fn, fn)

/* Fails the current test and does not return (longjmp to the runner).
 * Must only be called from the thread that runs the test. */
#ifdef _MSC_VER
__declspec(noreturn)
#endif
void tf_fail(const char *file, int line, const char *fmt, ...);

/* Informational output, indented under the test name. */
void tf_note(const char *fmt, ...);

/* Describes what the test is currently doing (matrix parameters, seed, ...).
 * The text is appended to any failure message.  Pass NULL to clear it. */
void tf_set_context(const char *fmt, ...);

/* Non-fatal failure that is safe to call from any thread; the runner fails
 * the test when it finishes. */
void tf_thread_fail(const char *file, int line, const char *fmt, ...);
int tf_thread_failures(void);
void tf_reset_thread_failures(void);

/* ---- run configuration (set from the command line) ----------------------- */
extern uint64_t tf_master_seed;
extern int tf_long_mode;          /* --long: more operations / seeds */
extern int tf_verbose;
extern char tf_tmpdir[260];       /* scratch directory for file-backed tests */

/* Derives a reproducible sub-seed from the master seed. */
uint64_t tf_derive_seed(uint64_t salt);

/* ---- assertions ---------------------------------------------------------- */
#define TF_CHECK(cond) \
    do { \
        if (!(cond)) { \
            tf_fail(__FILE__, __LINE__, "check failed: %s", #cond); \
        } \
    } while (0)

#define TF_CHECK_MSG(cond, ...) \
    do { \
        if (!(cond)) { \
            tf_fail(__FILE__, __LINE__, __VA_ARGS__); \
        } \
    } while (0)

#define TF_EQ_U64(a, b) \
    do { \
        uint64_t tf_a_ = (uint64_t)(a); \
        uint64_t tf_b_ = (uint64_t)(b); \
        if (tf_a_ != tf_b_) { \
            tf_fail(__FILE__, __LINE__, "%s == %s failed: 0x%llx (%llu) vs 0x%llx (%llu)", #a, #b, \
                    (unsigned long long)tf_a_, (unsigned long long)tf_a_, \
                    (unsigned long long)tf_b_, (unsigned long long)tf_b_); \
        } \
    } while (0)

#define TF_STATUS(expected, expr) \
    do { \
        dmsfz_status tf_s_ = (expr); \
        if (tf_s_ != (expected)) { \
            tf_fail(__FILE__, __LINE__, "%s returned %s (%d), expected %s", #expr, \
                    dmsfz_status_string(tf_s_), (int)tf_s_, dmsfz_status_string(expected)); \
        } \
    } while (0)

#define TF_OK(expr) TF_STATUS(DMSFZ_STATUS_OK, expr)

/* ---- deterministic RNG (splitmix64) ------------------------------------- */
typedef struct tf_rng {
    uint64_t state;
} tf_rng;

static inline void tf_rng_seed(tf_rng *r, uint64_t seed)
{
    r->state = seed;
}

static inline uint64_t tf_rng_next(tf_rng *r)
{
    uint64_t z = (r->state += 0x9E3779B97F4A7C15ull);
    z = (z ^ (z >> 30)) * 0xBF58476D1CE4E5B9ull;
    z = (z ^ (z >> 27)) * 0x94D049BB133111EBull;
    return z ^ (z >> 31);
}

/* Uniform-ish value in [0, n); n must be > 0. */
static inline uint64_t tf_rng_below(tf_rng *r, uint64_t n)
{
    return tf_rng_next(r) % n;
}

/* Value in [lo, hi] inclusive. */
static inline uint64_t tf_rng_range(tf_rng *r, uint64_t lo, uint64_t hi)
{
    return lo + tf_rng_below(r, hi - lo + 1u);
}

static inline void tf_rng_fill(tf_rng *r, void *buf, size_t len)
{
    uint8_t *p = (uint8_t *)buf;
    while (len >= 8) {
        uint64_t v = tf_rng_next(r);
        p[0] = (uint8_t)v;
        p[1] = (uint8_t)(v >> 8);
        p[2] = (uint8_t)(v >> 16);
        p[3] = (uint8_t)(v >> 24);
        p[4] = (uint8_t)(v >> 32);
        p[5] = (uint8_t)(v >> 40);
        p[6] = (uint8_t)(v >> 48);
        p[7] = (uint8_t)(v >> 56);
        p += 8;
        len -= 8;
    }
    if (len > 0) {
        uint64_t v = tf_rng_next(r);
        while (len-- > 0) {
            *p++ = (uint8_t)v;
            v >>= 8;
        }
    }
}

#ifdef __cplusplus
}
#endif

#endif /* TEST_FRAMEWORK_H */
