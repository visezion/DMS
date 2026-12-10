#!/usr/bin/env python3
"""Real-terminal test of the installer menu's keyboard (Linux only, needs passwordless sudo with `Defaults use_pty`).

Field report: with `curl ... | sudo bash` on Ubuntu 24.04 (sudo 1.9.15, use_pty) the menu showed and ignored every key.
This opens a pseudo-terminal like an SSH session, starts the menu in demo mode the ways people start it, presses
Down then Enter (which chooses "Exit" in the demo menu) and requires the installer to finish within the time limit.
Without working keys it hangs and the case fails.

usage: sudo-pipe-keys.py path/to/install.sh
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

CASES = [
    ("piped into sudo (curl | sudo bash)", f"cat '{SCRIPT}' | sudo bash -s -- --demo"),
    ("sudo without a pipe (sudo bash -c \"$(curl)\")", f"sudo bash -c \"$(cat '{SCRIPT}')\" _ --demo"),
    ("piped without sudo (root: curl | bash)", f"cat '{SCRIPT}' | bash -s -- --demo"),
]


def run(label: str, command: str, timeout: float = 25.0) -> bool:
    pid, fd = pty.fork()
    if pid == 0:
        fcntl.ioctl(0, termios.TIOCSWINSZ, struct.pack("HHHH", 40, 120, 0, 0))
        os.environ["TERM"] = "xterm-256color"
        os.execvp("bash", ["bash", "-c", command])

    output = b""
    deadline = time.time() + timeout
    sent = False
    status = None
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
        if not sent and b"Install DMS Server" in output:
            time.sleep(0.8)  # let the menu reach its key loop
            os.write(fd, b"\x1b[B")  # Down: "Exit"
            time.sleep(0.5)
            os.write(fd, b"\r")  # Enter
            sent = True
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

    ok = status is not None and os.WIFEXITED(status) and os.WEXITSTATUS(status) == 0 and sent
    tail = output[-300:].decode("utf-8", "replace").replace("\x1b", "^[")
    print(f"{'ok  ' if ok else 'FAIL'}  {label}: menu shown={sent} exit={status if status is None else os.waitstatus_to_exitcode(status)}")
    if not ok:
        print(f"      last output: {tail!r}")
    return ok


def main() -> int:
    results = [run(label, command) for label, command in CASES]
    print(f"\n{sum(results)} passed, {len(results) - sum(results)} failed")
    return 0 if all(results) else 1


if __name__ == "__main__":
    sys.exit(main())
