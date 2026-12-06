# DMS Freeze native storage engine (reference implementation) - optional CMake build.
#
# NOT VALIDATED ON THE DEVELOPMENT HOST: CMake is not installed there.  build.cmd (plain cl.exe) is the
# build that is exercised and the one the documentation describes.  This file mirrors build.cmd:
#   - core library, C17, warnings as errors
#   - on MSVC an OBJECT library compiled with /kernel (the kernel-compatibility compile check)
#   - Windows-only test executable and benchmark
cmake_minimum_required(VERSION 3.16)
project(dmsfz_storage_engine C)

set(CMAKE_C_STANDARD 17)
set(CMAKE_C_STANDARD_REQUIRED ON)
set(CMAKE_C_EXTENSIONS OFF)

set(DMSFZ_CORE_SOURCES
    src/dmsfz_crc32c.c
    src/dmsfz_status.c
    src/dmsfz_blockmap.c
    src/dmsfz_slots.c
    src/dmsfz_overlay_ram.c
    src/dmsfz_overlay_disk.c
    src/dmsfz_engine.c
    src/dmsfz_ctl.c)

add_library(dmsfz STATIC ${DMSFZ_CORE_SOURCES})
target_include_directories(dmsfz PUBLIC include PRIVATE src)
if(MSVC)
  target_compile_options(dmsfz PRIVATE /W4 /WX)
else()
  target_compile_options(dmsfz PRIVATE -Wall -Wextra -Wpedantic -Werror)
endif()

if(MSVC)
  # Compile-only check with the kernel-mode compiler mode (no WDK headers needed for this code).
  add_library(dmsfz_kernel_check OBJECT ${DMSFZ_CORE_SOURCES})
  target_include_directories(dmsfz_kernel_check PRIVATE include src)
  target_compile_options(dmsfz_kernel_check PRIVATE /kernel /W4 /WX)
endif()

if(WIN32)
  file(GLOB DMSFZ_TEST_SOURCES CONFIGURE_DEPENDS tests/*.c)
  add_executable(dmsfz_tests ${DMSFZ_TEST_SOURCES})
  target_link_libraries(dmsfz_tests PRIVATE dmsfz)
  target_include_directories(dmsfz_tests PRIVATE src)
  target_compile_definitions(dmsfz_tests PRIVATE _CRT_SECURE_NO_WARNINGS _CRT_NONSTDC_NO_WARNINGS)
  if(MSVC)
    target_compile_options(dmsfz_tests PRIVATE /W4 /WX)
  endif()

  add_executable(dmsfz_bench bench/bench_main.c)
  target_link_libraries(dmsfz_bench PRIVATE dmsfz)
  target_compile_definitions(dmsfz_bench PRIVATE _CRT_SECURE_NO_WARNINGS _CRT_NONSTDC_NO_WARNINGS)
  if(MSVC)
    target_compile_options(dmsfz_bench PRIVATE /W4 /WX)
  endif()

  enable_testing()
  add_test(NAME dmsfz_tests COMMAND dmsfz_tests)
endif()
