#!/usr/bin/env python3
"""Real-terminal test of the installer menu's keyboard (Linux only, needs passwordless sudo with `Defaults use_pty`).

Field reports: with `curl ... | sudo bash` on Ubuntu 24.04 (sudo 1.9.15, use_pty) the menu showed and ignored every key
(0.10.0), and the result screens (Status, Diagnostics: "Press q to go back") ignored q (0.10.2).
This opens a pseudo-terminal like an SSH session and starts the menu in demo mode the ways people start it. In each case it
chooses "Show a result screen", scrolls it, presses q, requires the menu to come back, then chooses "Exit" and requires the
installer to finish within the time limit. If any key is lost the run hangs and the case fails.

usage: sudo-pipe-keys.py path/to/install.sh
  DMS_TEST_PAGER=less|builtin  start the installer with DMS_PAGER set (CI uses less to prove the test catches the q bug)
  DMS_TEST_FLOW=menu           only press Up then Enter: Up wraps to "Exit", the last item of every demo menu, so this also
                               works with installers that have no result screen in the demo (CI: 0.10.0 must fail it)
"""
import fcntl
import os
import pty
import select
import struct
import sys
import termios
import time

SCRIPT = os.path.abspath(sys.argv[1] if len(sys.argv) > 1 else "deploy/scripts/install.sh")
PAGER = os.environ.get("DMS_TEST_PAGER", "")
ENV = f"DMS_PAGER={PAGER} " if PAGER in ("less", "builtin") else ""

CASES = [
    ("piped into sudo (curl | sudo bash)", f"cat '{SCRIPT}' | sudo {ENV}bash -s -- --demo"),
    ("sudo without a pipe (sudo bash -c \"$(curl)\")", f"sudo {ENV}bash -c \"$(cat '{SCRIPT}')\" _ --demo"),
    ("piped without sudo (root: curl | bash)", f"cat '{SCRIPT}' | {ENV}bash -s -- --demo"),
]

FLOW = os.environ.get("DMS_TEST_FLOW", "full")

MENU = b"Install DMS Server"
PAGER_MARK = b"to scroll, q to go back"  # the pager's footer (built-in) or prompt (less); not in any menu text
DOWN = b"\x1b[B"
UP = b"\x1b[A"


def run(label: str, command: str, timeout: float = 30.0) -> bool:
    pid, fd = pty.fork()
    if pid == 0:
        fcntl.ioctl(0, termios.TIOCSWINSZ, struct.pack("HHHH", 40, 120, 0, 0))
        os.environ["TERM"] = "xterm-256color"
        os.execvp("bash", ["bash", "-c", command])

    output = b""
    deadline = time.time() + timeout
    stage = "menu"  # menu -> pager -> back -> exit
    mark = 0  # where in the output the current stage started looking
    status = None

    def keys(*seq: bytes) -> None:
        time.sleep(0.8)  # let the screen reach its key loop
        for k in seq:
            os.write(fd, k)
            time.sleep(0.3)

    while time.time() < deadline:
        ready, _, _ = select.select([fd], [], [], 0.2)
        if ready:
            try:
                chunk = os.read(fd, 65536)
            except OSError:
                chunk = b""
            if not chunk:
                break
            output += chunk
        seen = output[mark:]
        if stage == "menu" and MENU in seen and FLOW == "menu":
            keys(UP, b"\r")  # Up wraps to the last item, "Exit"
            stage, mark = "exit", len(output)
        elif stage == "menu" and MENU in seen:
            keys(DOWN, b"\r")  # "Show a result screen"
            stage, mark = "pager", len(output)
        elif stage == "pager" and PAGER_MARK in seen:
            keys(DOWN, DOWN, b"\x1b[6~", b"q")  # scroll a little, a page, then q
            stage, mark = "back", len(output)
        elif stage == "back" and MENU in seen:
            keys(DOWN, DOWN, b"\r")  # "Exit"
            stage, mark = "exit", len(output)
        done, st = os.waitpid(pid, os.WNOHANG)
        if done:
            status = st
            break

    # The terminal closes (EIO) when the program ends; give it a moment to be reaped.
    end = time.time() + 5
    while status is None and time.time() < end:
        done, st = os.waitpid(pid, os.WNOHANG)
        if done:
            status = st
            break
        time.sleep(0.1)

    if status is None:
        try:
            os.kill(pid, 9)
            os.waitpid(pid, 0)
        except OSError:
            pass
    os.close(fd)

    ok = status is not None and os.WIFEXITED(status) and os.WEXITSTATUS(status) == 0 and stage == "exit"
    tail = output[-300:].decode("utf-8", "replace").replace("\x1b", "^[")
    code = None if status is None else os.waitstatus_to_exitcode(status)
    print(f"{'ok  ' if ok else 'FAIL'}  {label}: reached stage={stage} exit={code}")
    if not ok:
        print(f"      last output: {tail!r}")
    return ok


def main() -> int:
    if ENV:
        print(f"(installer started with {ENV.strip()})")
    if FLOW == "menu":
        print("(menu only: Up, Enter)")
    results = [run(label, command) for label, command in CASES]
    print(f"\n{sum(results)} passed, {len(results) - sum(results)} failed")
    return 0 if all(results) else 1


if __name__ == "__main__":
    sys.exit(main())
