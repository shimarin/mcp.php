#!/usr/bin/env python3
"""src/*.php を結合して単一ファイル mcp.php を生成するツール。

- 各ソースの <?php / ?> タグを除去し、先頭に1つだけ <?php を付ける
- @compat-since X.Y ... @compat-end ブロックは、ビルド目標バージョンが X.Y 以上なら除外する
- --minify で行コメント・空行を除去する軽量minify（CONFIG ブロックは保護）
- 生成後に php -l でシンタックスを検査する（php があれば）
"""

import argparse
import glob
import os
import re
import subprocess
import sys


def parse_version(s):
    parts = s.strip().split(".")
    nums = [int(p) for p in parts[:2]]
    while len(nums) < 2:
        nums.append(0)
    return tuple(nums)


def strip_php_tags(text):
    text = re.sub(r"^\s*<\?php\s*?\n?", "", text, count=1)
    text = re.sub(r"\?>\s*$", "", text)
    return text


def process_compat(text, target):
    lines = text.split("\n")
    out = []
    i = 0
    while i < len(lines):
        m = re.search(r"@compat-since\s+([\d.]+)", lines[i])
        if m:
            since = parse_version(m.group(1))
            j = i + 1
            while j < len(lines) and "@compat-end" not in lines[j]:
                j += 1
            block = lines[i + 1:j]          # マーカー行を除いた中身
            if target < since:
                out.extend(block)           # まだ必要なので残す
            # target >= since はブロックごと除外
            i = j + 1
            continue
        if "@compat-end" in lines[i]:
            i += 1
            continue
        out.append(lines[i])
        i += 1
    return "\n".join(out)


def minify(text):
    out = []
    in_config = False
    for line in text.split("\n"):
        if "BEGIN CONFIG" in line:
            in_config = True
            out.append(line)
            continue
        if "END CONFIG" in line:
            in_config = False
            out.append(line)
            continue
        if in_config:
            out.append(line)
            continue
        s = line.strip()
        if s == "":
            continue
        if s.startswith("//") or s.startswith("#"):
            continue
        if s.startswith("/*") and s.endswith("*/"):
            continue
        out.append(s)
    return "\n".join(out)


def build(src_dir, out_path, target, do_minify):
    files = sorted(glob.glob(os.path.join(src_dir, "*.php")))
    if not files:
        print("ソースが見つかりません: %s/*.php" % src_dir, file=sys.stderr)
        return 1

    chunks = []
    for f in files:
        with open(f, "r", encoding="utf-8") as fh:
            chunks.append(strip_php_tags(fh.read()).rstrip())

    body = "\n\n".join(chunks)
    body = process_compat(body, target)
    if do_minify:
        body = minify(body)

    banner = (
        "<?php\n"
        "// ============================================================\n"
        "//  mcp.php — 総合Webサイト管理MCPサーバー (generated, do not edit)\n"
        "//  Source: %s/   Build: build/build.py   PHP target: %d.%d\n"
        "//  設置先で編集してよいのは下記 CONFIG ブロックのみ。\n"
        "// ============================================================\n"
        % (src_dir, target[0], target[1])
    )

    with open(out_path, "w", encoding="utf-8") as fh:
        fh.write(banner + "\n" + body + "\n")

    print("生成: %s (%d ソース, target PHP %d.%d%s)"
          % (out_path, len(files), target[0], target[1],
             ", minified" if do_minify else ""))
    return lint(out_path)


def lint(out_path):
    php = which("php")
    if not php:
        print("php が無いため php -l はスキップしました")
        return 0
    r = subprocess.run([php, "-l", out_path],
                       stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    sys.stdout.write(r.stdout.decode("utf-8", "replace"))
    return r.returncode


def which(name):
    for p in os.environ.get("PATH", "").split(os.pathsep):
        cand = os.path.join(p, name)
        if os.path.isfile(cand) and os.access(cand, os.X_OK):
            return cand
    return None


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--src", default="src")
    ap.add_argument("--out", default="mcp.php")
    ap.add_argument("--php-target", default="5.6")
    ap.add_argument("--minify", action="store_true")
    args = ap.parse_args()
    sys.exit(build(args.src, args.out, parse_version(args.php_target), args.minify))


if __name__ == "__main__":
    main()
