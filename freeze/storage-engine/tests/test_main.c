/*
 * Test runner for the DMS Freeze storage engine reference implementation.
 *
 *   dmsfz_tests.exe [--seed N] [--repeat N] [--filter TEXT] [--list]
 *                   [--long] [--verbose] [--tmpdir DIR]
 *
 * The master seed is printed on every run; every randomised test derives its
 * own sub-seeds from it, so any failure is reproducible with --seed.
 */
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>

#include <setjmp.h>
#include <stdarg.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "test_framework.h"

void register_basic_tests(void);
void register_engine_tests(void);
void register_invariant_tests(void);
void register_fuzz_tests(void);
void register_mt_tests(void);
void register_exhaustion_tests(void);
void register_fault_tests(void);
void register_ctl_tests(void);

uint64_t tf_master_seed = 0;
int tf_long_mode = 0;
int tf_verbose = 0;
char tf_tmpdir[260];

#define MAX_TESTS 256

typedef struct test_entry {
    const char *name;
    tf_fn fn;
} test_entry;

static test_entry g_tests[MAX_TESTS];
static int g_ntests = 0;

static jmp_buf g_jmp;
static int g_in_test = 0;
static char g_fail_msg[1400];
static char g_context[300];

static SRWLOCK g_tf_lock = SRWLOCK_INIT;
static int g_thread_failures = 0;
static char g_thread_msgs[8][512];

void tf_register(const char *name, tf_fn fn)
{
    if (g_ntests < MAX_TESTS) {
        g_tests[g_ntests].name = name;
        g_tests[g_ntests].fn = fn;
        g_ntests++;
    } else {
        fprintf(stderr, "too many tests registered\n");
        exit(2);
    }
}

void tf_set_context(const char *fmt, ...)
{
    va_list ap;

    if (fmt == NULL) {
        g_context[0] = '\0';
        return;
    }
    va_start(ap, fmt);
    vsnprintf(g_context, sizeof(g_context), fmt, ap);
    va_end(ap);
}

void tf_fail(const char *file, int line, const char *fmt, ...)
{
    va_list ap;
    char body[900];
    const char *base = strrchr(file, '\\');

    va_start(ap, fmt);
    vsnprintf(body, sizeof(body), fmt, ap);
    va_end(ap);
    snprintf(g_fail_msg, sizeof(g_fail_msg), "%s:%d: %s%s%s%s", base != NULL ? base + 1 : file, line,
             body, g_context[0] != '\0' ? "\n    [context: " : "", g_context,
             g_context[0] != '\0' ? "]" : "");
    if (g_in_test) {
        longjmp(g_jmp, 1);
    }
    fprintf(stderr, "FATAL outside test: %s\n", g_fail_msg);
    exit(2);
}

void tf_note(const char *fmt, ...)
{
    va_list ap;

    printf("    ");
    va_start(ap, fmt);
    vprintf(fmt, ap);
    va_end(ap);
    printf("\n");
    fflush(stdout);
}

void tf_thread_fail(const char *file, int line, const char *fmt, ...)
{
    va_list ap;
    char body[400];
    const char *base = strrchr(file, '\\');

    va_start(ap, fmt);
    vsnprintf(body, sizeof(body), fmt, ap);
    va_end(ap);

    AcquireSRWLockExclusive(&g_tf_lock);
    if (g_thread_failures < 8) {
        snprintf(g_thread_msgs[g_thread_failures], sizeof(g_thread_msgs[0]), "%s:%d: %s",
                 base != NULL ? base + 1 : file, line, body);
    }
    g_thread_failures++;
    ReleaseSRWLockExclusive(&g_tf_lock);
}

int tf_thread_failures(void)
{
    return g_thread_failures;
}

void tf_reset_thread_failures(void)
{
    g_thread_failures = 0;
}

uint64_t tf_derive_seed(uint64_t salt)
{
    tf_rng r;
    tf_rng_seed(&r, tf_master_seed ^ (salt * 0xA24BAED4963EE407ull));
    (void)tf_rng_next(&r);
    return tf_rng_next(&r);
}

/* ------------------------------------------------------------------------ */

static double now_ms(void)
{
    LARGE_INTEGER f;
    LARGE_INTEGER c;

    QueryPerformanceFrequency(&f);
    QueryPerformanceCounter(&c);
    return (double)c.QuadPart * 1000.0 / (double)f.QuadPart;
}

static uint64_t parse_u64(const char *s)
{
    return (uint64_t)_strtoui64(s, NULL, 0);
}

static void make_tmpdir(const char *requested_parent)
{
    char parent[260];

    if (requested_parent != NULL) {
        snprintf(parent, sizeof(parent), "%s", requested_parent);
    } else {
        DWORD n = GetTempPathA(sizeof(parent), parent);
        if (n == 0 || n >= sizeof(parent)) {
            fprintf(stderr, "cannot determine the temp directory\n");
            exit(2);
        }
        if (parent[n - 1] == '\\') {
            parent[n - 1] = '\0';
        }
    }
    /* Always a fresh private subdirectory: we only ever delete what we created. */
    snprintf(tf_tmpdir, sizeof(tf_tmpdir), "%s\\dmsfz-selftest-%lu", parent,
             (unsigned long)GetCurrentProcessId());
    CreateDirectoryA(parent, NULL);
    if (!CreateDirectoryA(tf_tmpdir, NULL) && GetLastError() != ERROR_ALREADY_EXISTS) {
        fprintf(stderr, "cannot create scratch directory %s (error %lu)\n", tf_tmpdir,
                (unsigned long)GetLastError());
        exit(2);
    }
}

static void cleanup_tmpdir(void)
{
    char pattern[300];
    WIN32_FIND_DATAA fd;
    HANDLE h;

    snprintf(pattern, sizeof(pattern), "%s\\*", tf_tmpdir);
    h = FindFirstFileA(pattern, &fd);
    if (h != INVALID_HANDLE_VALUE) {
        do {
            if (!(fd.dwFileAttributes & FILE_ATTRIBUTE_DIRECTORY)) {
                char path[400];
                snprintf(path, sizeof(path), "%s\\%s", tf_tmpdir, fd.cFileName);
                DeleteFileA(path);
            }
        } while (FindNextFileA(h, &fd));
        FindClose(h);
    }
    RemoveDirectoryA(tf_tmpdir);
}

static void register_all(void)
{
    register_basic_tests();
    register_engine_tests();
    register_invariant_tests();
    register_fuzz_tests();
    register_mt_tests();
    register_exhaustion_tests();
    register_fault_tests();
    register_ctl_tests();
}

int main(int argc, char **argv)
{
    const char *filter = NULL;
    const char *tmp_parent = NULL;
    int list_only = 0;
    int repeat = 1;
    int seed_given = 0;
    uint64_t base_seed = 0;
    int i;
    int run;
    int total_passed = 0;
    int total_failed = 0;
    int total_run = 0;
    double t_start;

    for (i = 1; i < argc; i++) {
        if (strcmp(argv[i], "--seed") == 0 && i + 1 < argc) {
            base_seed = parse_u64(argv[++i]);
            seed_given = 1;
        } else if (strcmp(argv[i], "--repeat") == 0 && i + 1 < argc) {
            repeat = atoi(argv[++i]);
            if (repeat < 1) {
                repeat = 1;
            }
        } else if (strcmp(argv[i], "--filter") == 0 && i + 1 < argc) {
            filter = argv[++i];
        } else if (strcmp(argv[i], "--tmpdir") == 0 && i + 1 < argc) {
            tmp_parent = argv[++i];
        } else if (strcmp(argv[i], "--list") == 0) {
            list_only = 1;
        } else if (strcmp(argv[i], "--long") == 0) {
            tf_long_mode = 1;
        } else if (strcmp(argv[i], "--verbose") == 0) {
            tf_verbose = 1;
        } else {
            printf("usage: %s [--seed N] [--repeat N] [--filter TEXT] [--list] [--long] [--verbose] "
                   "[--tmpdir DIR]\n",
                   argv[0]);
            return strcmp(argv[i], "--help") == 0 ? 0 : 2;
        }
    }

    register_all();

    if (list_only) {
        for (i = 0; i < g_ntests; i++) {
            printf("%s\n", g_tests[i].name);
        }
        return 0;
    }

    if (!seed_given) {
        LARGE_INTEGER c;
        QueryPerformanceCounter(&c);
        base_seed = (uint64_t)c.QuadPart ^ ((uint64_t)GetCurrentProcessId() << 32) ^
                    (uint64_t)GetTickCount64() * 0x9E3779B97F4A7C15ull;
        base_seed ^= base_seed >> 29;
    }

    make_tmpdir(tmp_parent);
    printf("DMS Freeze storage engine tests  (user-mode harness, %d tests registered)\n", g_ntests);
    printf("scratch directory: %s\n", tf_tmpdir);
    t_start = now_ms();

    for (run = 0; run < repeat; run++) {
        int passed = 0;
        int failed = 0;
        int ran = 0;

        if (repeat == 1) {
            tf_master_seed = base_seed;
        } else {
            tf_rng r;
            tf_rng_seed(&r, base_seed + (uint64_t)run * 0x9E3779B97F4A7C15ull);
            tf_master_seed = tf_rng_next(&r);
        }
        printf("\n== run %d/%d  master seed = 0x%016llx  (reproduce with --seed 0x%llx%s)\n", run + 1,
               repeat, (unsigned long long)tf_master_seed, (unsigned long long)tf_master_seed,
               tf_long_mode ? " --long" : "");

        for (i = 0; i < g_ntests; i++) {
            double t0;
            double dt;

            if (filter != NULL && strstr(g_tests[i].name, filter) == NULL) {
                continue;
            }
            ran++;
            printf("[%3d] %-46s", ran, g_tests[i].name);
            fflush(stdout);
            tf_reset_thread_failures();
            tf_set_context(NULL);
            t0 = now_ms();
            g_in_test = 1;
            if (setjmp(g_jmp) == 0) {
                g_tests[i].fn();
                g_in_test = 0;
                dt = now_ms() - t0;
                if (tf_thread_failures() > 0) {
                    int k;
                    printf(" FAIL (%.1f ms)\n", dt);
                    for (k = 0; k < tf_thread_failures() && k < 8; k++) {
                        printf("    worker failure: %s\n", g_thread_msgs[k]);
                    }
                    failed++;
                } else {
                    printf(" ok   (%.1f ms)\n", dt);
                    passed++;
                }
            } else {
                g_in_test = 0;
                dt = now_ms() - t0;
                printf(" FAIL (%.1f ms)\n    %s\n", dt, g_fail_msg);
                failed++;
            }
            fflush(stdout);
        }

        printf("-- run %d: %d passed, %d failed, %d executed\n", run + 1, passed, failed, ran);
        total_passed += passed;
        total_failed += failed;
        total_run += ran;
        if (failed > 0) {
            printf("FAILED with master seed 0x%016llx\n", (unsigned long long)tf_master_seed);
            break;
        }
    }

    printf("\nTOTAL: %d passed, %d failed (%d executed) in %.2f s\n", total_passed, total_failed,
           total_run, (now_ms() - t_start) / 1000.0);
    cleanup_tmpdir();
    return total_failed == 0 ? 0 : 1;
}
