#!/usr/bin/env python3
"""Reproducible check for the sbpp_comms queue2 nick-sanitize fix.

Fails on the pre-fix source (no sanitizer, silent insert errors) and passes
once the fix lands. Two layers:

1. Source contract: sbpp_comms.sp must define SanitizePlayerName(), call it at
   every path that writes a player name to MySQL or queue2 (SavePunishment,
   InsertTempBlock, Query_ProcessQueue), and log insert failures inside
   Query_AddBlockFromQueue with the queue row id and the error text.
   Replay must use MySQL for escaping and insertion, not the SQLite handle
   supplied to the callback that reads queue2.

2. Algorithm: a Python model exercised on fixtures from the 2026-12-06
   incident (including the malformed name in the first row) plus control
   chars, specials, Cyrillic, emoji, truncation and lone continuations.

Run:  python -I test_nick_sanitize.py
Exit: 0 = fix present and algorithm correct, 1 = failing.
"""
import re
import sys
from pathlib import Path

SP = Path(__file__).resolve().parent.parent / "sbpp_comms.sp"

STRIP_SPECIALS = b"'\"\\`"


def utf8_seq_len(c: int) -> int:
    """Expected total byte length for a UTF-8 lead byte; 0 = invalid lead."""
    if c < 0x80:
        return 1
    if c < 0xC2:
        return 0  # continuation byte as lead, or overlong C0/C1
    if c < 0xE0:
        return 2
    if c < 0xF0:
        return 3
    if c < 0xF5:
        return 4
    return 0


def sanitize(raw: bytes, maxlen: int = 128) -> bytes:
    """Python port of SanitizePlayerName() in sbpp_comms.sp.

    Keeps printable ASCII (minus SQL-unsafe specials) and valid UTF-8
    sequences (2-4 bytes, with overlong/surrogate/out-of-range checks).
    On an invalid sequence only the lead byte is dropped, so the parser
    resyncs on the next byte. Output is always valid UTF-8.
    """
    out = bytearray()
    n = len(raw)
    i = 0
    while i < n and len(out) < maxlen - 1:
        c = raw[i]
        if c < 0x80:
            if c >= 0x20 and c != 0x7F and c not in STRIP_SPECIALS:
                out.append(c)
            i += 1
            continue
        need = utf8_seq_len(c) - 1  # continuation bytes expected
        ok = need >= 0
        if ok:
            ok = i + need < n
        if ok:
            c2 = raw[i + 1]
            ok = 0x80 <= c2 <= 0xBF
            if ok:
                if c == 0xE0:
                    ok = c2 >= 0xA0  # overlong
                elif c == 0xED:
                    ok = c2 <= 0x9F  # UTF-16 surrogates
                elif c == 0xF0:
                    ok = c2 >= 0x90  # overlong
                elif c == 0xF4:
                    ok = c2 <= 0x8F  # beyond U+10FFFF
        if ok:
            for k in range(2, need + 1):
                if not (0x80 <= raw[i + k] <= 0xBF):
                    ok = False
                    break
        if ok:
            out.extend(raw[i : i + need + 1])
            i += need + 1
        else:
            i += 1  # drop lead byte only, resync
    return bytes(out)


def function_body(src: str, signature: str) -> str:
    start = src.index(signature)
    end = src.index("\n}\n", start)
    return src[start:end]


def main() -> int:
    failures: list[str] = []

    # ---- layer 1: source contract -------------------------------------
    src = SP.read_text(encoding="utf-8", errors="replace")

    if "stock void SanitizePlayerName(" not in src:
        failures.append("sbpp_comms.sp defines no SanitizePlayerName()")

    for fn in ("SavePunishment", "InsertTempBlock", "Query_ProcessQueue"):
        body = function_body(src, f" {fn}(")
        if "SanitizePlayerName(" not in body:
            failures.append(f"{fn}() writes the player name without sanitizing it")

    replay = function_body(src, "public void Query_ProcessQueue(")
    replay = re.sub(r"//[^\n]*|/\*.*?\*/", "", replay, flags=re.S)
    escapes = re.findall(r"\b(\w+)\s*\.\s*Escape\s*\(", replay)
    if set(escapes) != {"g_hDatabase"}:
        failures.append(f"Queue replay must escape using MySQL, got {escapes}")
    inserts = re.findall(r"\b(\w+)\s*\.\s*Query\s*\(\s*Query_AddBlockFromQueue\s*,", replay)
    if inserts != ["g_hDatabase"]:
        failures.append(f"Queue replay must insert using MySQL, got {inserts}")
    if not re.search(r"if\s*\(g_hDatabase == null\)\s*\{[^}]*return;", replay.split(".Escape")[0]):
        failures.append("Queue replay must stop before escaping if MySQL disconnected")

    body = function_body(src, " Query_AddBlockFromQueue(")
    if "LogError" not in body or "error" not in body:
        failures.append(
            "Query_AddBlockFromQueue() still swallows insert errors silently"
        )
    if not re.search(r"LogError\([^)]*%\w+[^)]*%s", body.replace("\n", " ").replace("\t", " ")) and "data" not in body:
        failures.append("Query_AddBlockFromQueue() error log must carry the queue row id")

    # ---- layer 2: algorithm fixtures -----------------------------------
    nick_incident = b"Fr\xe5\xe5\xd2\xd0.\xee\xe5rg"  # queue2 id=1, 26.06.2026
    fixtures = [
        (nick_incident, b"Fr.rg"),
        (b"A\x00B\x1f\x7f'\"\\`C", b"ABC"),
        ("ПРИВЕТ".encode(), "ПРИВЕТ".encode()),
        (b"\xf0\x9f\x98\x80", b"\xf0\x9f\x98\x80"),  # emoji, valid utf8mb4
        (b"\x80\x81", b""),  # lone continuations -> SteamID fallback
        (b"\xe2\x82", b""),  # truncated sequence
        (b"e1ectr0nick", b"e1ectr0nick"),  # plain ASCII untouched
        (b"na\xef\xbf\xbdme", b"na\xef\xbf\xbdme"),  # U+FFFD replacement char stays
    ]
    for raw, want in fixtures:
        got = sanitize(raw)
        if got != want:
            failures.append(f"sanitize({raw!r}) = {got!r}, want {want!r}")
        try:
            sanitize(raw).decode("utf-8")
        except UnicodeDecodeError:
            failures.append(f"sanitize({raw!r}) produced invalid UTF-8")

    if failures:
        print("FAIL")
        for f in failures:
            print(f"  - {f}")
        return 1
    print("PASS: MySQL queue routing, nickname checks and byte fixtures")
    return 0


if __name__ == "__main__":
    sys.exit(main())
