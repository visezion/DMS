r"""
Static scan of the storage-engine core for constructs that must not appear in kernel-compatible code.

  python -I tools\scan_core.py          (run from freeze\storage-engine; build.cmd does this when Python exists)

Checks, over src\*.c, src\*.h and include\*.h:
  * recursion: builds the call graph of every function defined in the core and reports any cycle
    (direct or mutual).  Calls through function pointers (shim/backend callbacks) are not edges.
  * banned constructs: float/double, CRT heap (malloc/calloc/realloc), stdio, errno, alloca, setjmp,
    hosted headers (stdio.h, stdlib.h, errno.h, math.h, time.h, windows.h, ntddk.h, wdm.h)
  * variable-length arrays (heuristic: an array declaration whose bound contains a lower-case identifier)

This is a text scan, not a compiler: it complements /kernel, the /NODEFAULTLIB import check and /analyze,
it does not replace them.  Exit status 0 = clean, 1 = findings.
"""
import glob
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
src_c = sorted(glob.glob(os.path.join(ROOT, "src", "*.c")))
src_h = sorted(glob.glob(os.path.join(ROOT, "src", "*.h")))
inc_h = sorted(glob.glob(os.path.join(ROOT, "include", "*.h")))


def strip_comments(text):
    text = text.replace("\r\n", "\n")
    text = re.sub(r"/\*.*?\*/", lambda m: "\n" * m.group(0).count("\n"), text, flags=re.S)
    text = re.sub(r"//[^\n]*", " ", text)
    return text


def strip_strings(text):
    return re.sub(r'"(?:\\.|[^"\\])*"', '""', text)


func_re = re.compile(r"^(?:static\s+)?(?:inline\s+)?[A-Za-z_][\w\s\*]*?\b([A-Za-z_]\w*)\s*\(([^;{}]*)\)\s*\n\{", re.M)
call_re = re.compile(r"\b([A-Za-z_]\w*)\s*\(")

defs = {}
for f in src_c + src_h:
    text = strip_strings(strip_comments(open(f, newline="").read()))
    for m in func_re.finditer(text):
        name = m.group(1)
        if name in ("if", "while", "for", "switch", "sizeof"):
            continue
        start = m.end() - 1
        depth = 0
        i = start
        while i < len(text):
            if text[i] == "{":
                depth += 1
            elif text[i] == "}":
                depth -= 1
                if depth == 0:
                    break
            i += 1
        defs[name] = text[start:i + 1]

names = set(defs)
graph = {n: set() for n in names}
for n, body in defs.items():
    for c in call_re.findall(body):
        if c in names:
            graph[n].add(c)

WHITE, GREY, BLACK = 0, 1, 2
colour = {n: WHITE for n in names}
cycles = []
for root in sorted(names):
    if colour[root] != WHITE:
        continue
    colour[root] = GREY
    stack = [(root, iter(sorted(graph[root])))]
    path = [root]
    while stack:
        node, it = stack[-1]
        nxt = next(it, None)
        if nxt is None:
            colour[node] = BLACK
            stack.pop()
            path.pop()
            continue
        if colour[nxt] == GREY:
            cycles.append(path[path.index(nxt):] + [nxt])
        elif colour[nxt] == WHITE:
            colour[nxt] = GREY
            stack.append((nxt, iter(sorted(graph[nxt]))))
            path.append(nxt)

patterns = [
    (r"\bfloat\b", "float"),
    (r"\bdouble\b", "double"),
    (r"\bmalloc\s*\(|\bcalloc\s*\(|\brealloc\s*\(", "CRT heap"),
    (r"\bprintf\b|\bfprintf\b|\bsnprintf\b|\bsprintf\b|\bputs\b|\bFILE\b", "stdio"),
    (r"\berrno\b", "errno"),
    (r"#\s*include\s*<(stdio|stdlib|errno|math|windows|ntddk|wdm|time)\.h>", "hosted header"),
    (r"\balloca\b|\b_alloca\b", "alloca"),
    (r"\bsetjmp\b|\blongjmp\b", "setjmp"),
]
findings = []
for f in src_c + src_h + inc_h:
    code = strip_comments(open(f, newline="").read())
    lines = code.splitlines()
    for pat, why in patterns:
        for m in re.finditer(pat, code):
            line = code[:m.start()].count("\n") + 1
            findings.append("%s:%d: %s: %s" % (os.path.basename(f), line, why, lines[line - 1].strip()))

for f in src_c:
    code = strip_comments(open(f, newline="").read())
    for i, ln in enumerate(code.splitlines(), 1):
        m = re.match(r"\s*(?:const\s+|static\s+)*[A-Za-z_]\w*[\s\*]+\**[A-Za-z_]\w*\[([^\]]+)\]\s*(?:=|;)", ln)
        if m and "sizeof" not in m.group(1):
            idents = re.findall(r"[A-Za-z_]\w*", m.group(1))
            if any(not re.fullmatch(r"[A-Z0-9_]+", x) and not x[0].isdigit() for x in idents):
                findings.append("%s:%d: possible variable-length array: %s" % (os.path.basename(f), i, ln.strip()))

print("[scan] %d functions, %d call edges" % (len(names), sum(len(v) for v in graph.values())))
ok = True
if cycles:
    ok = False
    for c in cycles:
        print("[scan] RECURSION: " + " -> ".join(c))
else:
    print("[scan] no recursion (direct or mutual)")
if findings:
    ok = False
    for x in findings:
        print("[scan] " + x)
else:
    print("[scan] no float/double, CRT heap, stdio, errno, alloca, setjmp, hosted headers or VLAs")
sys.exit(0 if ok else 1)
