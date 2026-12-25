#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
make_sample.py —— 为 Laravel -> Go 重构生成生产结构的小样本 SQLite 库。

功能概览：
    1. 读取主库 / 评论库备份自身的 sqlite_master 真实 DDL 初始化两个样本空库
       （自动过滤 sqlite_sequence / sqlite_stat1 等内部对象；数据写完后再建索引）。
    2. 主库样本：
       - 小表全量复制；Laravel 临时表 / 队列表 / 主库遗留评论三表仅保留空结构；
       - videos 分层抽取：最新 60 + 多分片 50 + 软删除/失效/异常 40 +
         有 mobile_download_path 或有弹幕 50；
       - video_parts / favorite_list_videos / subscription_videos / audio_parts /
         download_queue / danmaku_files 按抽中的视频 ID 关联保留；
       - danmaku 按抽中的 cid（或 video_id）用 ROW_NUMBER() 每个分片最多 150 条。
    3. 评论库样本：
       - comments 按主库样本抽中的视频 ID，每个视频最多 120 条，并尽量补齐 root/parent
         祖先评论以保留楼中楼关联；
       - comment_users 只复制被抽中评论引用到的 mid；
       - emotes 优先复制评论实际用到的表情包，再补齐至最多 3000 条。
    4. 强制脱敏：settings / users 以及含敏感列名的表全部替换为 "REDACTED"，
       并在终端打印脱敏清单、两个样本库大小和各表行数统计。
    5. 在输出目录生成与样本库配套的 comments-db-split.json 拆分标记。

只使用 Python 3 标准库，不依赖任何第三方包。
"""

import argparse
import datetime
import json
import os
import re
import shutil
import sqlite3
import sys

# ---------------------------------------------------------------------------
# 采样与容量控制常量
# ---------------------------------------------------------------------------
MAIN_SAMPLE_NAME = "database_sample.sqlite"
COMMENTS_SAMPLE_NAME = "comments_sample.sqlite"
MARKER_NAME = "comments-db-split.json"

REDACTED = "REDACTED"

# 评论库三表（由 config/database.php 的 sqlite_comments 连接承载）
COMMENTS_TABLES = ("comments", "comment_users", "emotes")

# 仅保留空表结构、不复制数据的表：
# - Laravel 框架临时 / 队列垃圾表；
# - 主库中可能残留的旧评论三表（拆分后只读兼容，样本不复制行）。
EMPTY_ONLY_TABLES = {
    "sessions",
    "cache",
    "cache_locks",
    "jobs",
    "job_batches",
    "failed_jobs",
    "password_reset_tokens",
    "comments",
    "comment_users",
    "emotes",
}

# 全量复制的小表（配置 / 收藏夹 / 订阅 / 用户 / 迁移记录）
FULL_COPY_TABLES = (
    "migrations",
    "users",
    "favorite_lists",
    "settings",
    "subscriptions",
)

# 按抽中视频 ID 过滤的关联表
VIDEO_SCOPED_TABLES = (
    "video_parts",
    "favorite_list_videos",
    "subscription_videos",
    "audio_parts",
    "download_queue",
)

# videos 分层抽样配额
LATEST_VIDEO_LIMIT = 60
MULTI_PART_VIDEO_LIMIT = 50
ABNORMAL_VIDEO_LIMIT = 40
DOWNLOAD_OR_DANMAKU_VIDEO_LIMIT = 50

# 大表抽样上限
DANMAKU_PER_CID_LIMIT = 150
COMMENTS_PER_VIDEO_LIMIT = 120
EMOTES_TOTAL_LIMIT = 3000

# 小表阈值：upper / covers / coverables 在该阈值内全量复制，否则按关联过滤
SMALL_TABLE_THRESHOLD = 2000

TYPE_ORDER = {"table": 0, "view": 1, "index": 2, "trigger": 3}


# ---------------------------------------------------------------------------
# 基础工具
# ---------------------------------------------------------------------------
def qi(name):
    """SQLite 标识符引用。"""
    return '"' + str(name).replace('"', '""') + '"'


def human_size(size):
    value = float(size)
    for unit in ("B", "KB", "MB", "GB"):
        if value < 1024.0 or unit == "GB":
            if unit == "B":
                return "%d B" % int(value)
            return "%.2f %s" % (value, unit)
        value /= 1024.0
    return "%d B" % int(size)


def uri_path(path):
    """把本地路径转换为 SQLite URI 安全的路径部分。"""
    p = os.path.abspath(path)
    for ch, rep in (
        ("%", "%25"),
        ("?", "%3F"),
        ("#", "%23"),
        (" ", "%20"),
    ):
        p = p.replace(ch, rep)
    return p


def table_exists(conn, schema, table):
    row = conn.execute(
        "SELECT 1 FROM %s.sqlite_master WHERE type='table' AND name = ?" % schema,
        (table,),
    ).fetchone()
    return row is not None


def table_columns(conn, schema, table):
    rows = conn.execute("PRAGMA %s.table_info(%s)" % (schema, qi(table))).fetchall()
    return [r[1] for r in rows]


def dest_tables(conn):
    rows = conn.execute(
        "SELECT name FROM main.sqlite_master "
        "WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
    ).fetchall()
    return [r[0] for r in rows]


def source_tables(conn):
    rows = conn.execute(
        "SELECT name FROM src.sqlite_master "
        "WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
    ).fetchall()
    return [r[0] for r in rows]


def count_rows(conn, schema, table):
    return conn.execute(
        "SELECT COUNT(*) FROM %s.%s" % (schema, qi(table))
    ).fetchone()[0]


def intval(value, default=0):
    try:
        if value is None or value == "":
            return default
        return int(value)
    except (TypeError, ValueError):
        return default


def print_step(message):
    print(message, flush=True)


# ---------------------------------------------------------------------------
# 连接与 schema 初始化
# ---------------------------------------------------------------------------
def create_dest_conn(path):
    """创建写入用的目标库连接，并关闭同步 / 日志以加速导入。"""
    if os.path.exists(path):
        os.remove(path)
    for suffix in ("-wal", "-shm", "-journal"):
        sidecar = path + suffix
        if os.path.exists(sidecar):
            os.remove(sidecar)

    conn = sqlite3.connect(path, isolation_level=None, uri=True)
    conn.execute("PRAGMA foreign_keys = OFF")
    conn.execute("PRAGMA journal_mode = OFF")
    conn.execute("PRAGMA synchronous = OFF")
    conn.execute("PRAGMA temp_store = MEMORY")
    conn.execute("PRAGMA cache_size = -65536")
    return conn


def attach_source(conn, path):
    """以只读方式 ATTACH 备份库，尽量避免触碰备份文件（含 WAL/SHM）。"""
    candidates = []
    if os.path.exists(path + "-wal"):
        # 备份带未 checkpoint 的 WAL 时必须正常只读打开以读取 WAL 内容
        candidates.append("file:%s?mode=ro" % uri_path(path))
    else:
        candidates.append("file:%s?mode=ro&immutable=1" % uri_path(path))
    candidates.extend(
        [
            "file:%s?mode=ro" % uri_path(path),
            os.path.abspath(path),
        ]
    )
    last_error = None
    for uri in candidates:
        try:
            conn.execute("ATTACH DATABASE ? AS src", (uri,))
            conn.execute("SELECT COUNT(*) FROM src.sqlite_master").fetchone()
            return uri
        except sqlite3.Error as exc:
            last_error = exc
            try:
                conn.execute("DETACH DATABASE src")
            except sqlite3.Error:
                pass
    raise RuntimeError("无法打开备份库 %s：%s" % (path, last_error))


def read_schema(conn, table_filter=None):
    sql = (
        "SELECT type, name, tbl_name, sql FROM src.sqlite_master "
        "WHERE sql IS NOT NULL "
        "AND name NOT LIKE 'sqlite_%' "
        "AND tbl_name NOT LIKE 'sqlite_%'"
    )
    params = ()
    if table_filter is not None:
        tables = list(table_filter)
        if not tables:
            return []
        sql += " AND tbl_name IN (%s)" % ",".join("?" for _ in tables)
        params = tuple(tables)
    rows = conn.execute(sql, params).fetchall()
    rows.sort(key=lambda r: TYPE_ORDER.get(r[0], 9))
    return rows


def init_schema(conn, table_filter=None):
    """按备份库真实 DDL 建表/视图，返回稍后执行的索引与触发器 SQL。"""
    objects = read_schema(conn, table_filter)
    tables = [r for r in objects if r[0] == "table"]
    views = [r for r in objects if r[0] == "view"]
    post_objects = [r[3] for r in objects if r[0] in ("index", "trigger")]

    created = []
    for _, name, _, sql in tables:
        try:
            conn.execute(sql)
            created.append(name)
        except sqlite3.OperationalError as exc:
            if "already exists" not in str(exc).lower():
                raise

    for _, name, _, sql in views:
        try:
            conn.execute(sql)
        except sqlite3.OperationalError as exc:
            if "already exists" not in str(exc).lower():
                print_step("  [警告] 创建视图 %s 失败: %s" % (name, exc))

    return created, post_objects


def apply_post_objects(conn, post_objects):
    """数据写完后补建索引 / 触发器（比边写边维护索引快得多）。"""
    for sql in post_objects:
        try:
            conn.execute(sql)
        except sqlite3.OperationalError as exc:
            if "already exists" not in str(exc).lower():
                raise RuntimeError("创建索引/触发器失败: %s\nSQL: %s" % (exc, sql))


def copy_table(conn, table, where="", params=()):
    """把 src.table 复制到 main.table（表不存在时静默跳过）。"""
    if not table_exists(conn, "src", table) or not table_exists(conn, "main", table):
        return 0

    src_cols = table_columns(conn, "src", table)
    dst_cols = table_columns(conn, "main", table)
    src_set = set(src_cols)
    cols = [c for c in dst_cols if c in src_set]
    if not cols:
        return 0

    col_list = ", ".join(qi(c) for c in cols)
    src_col_list = ", ".join("s." + qi(c) for c in cols)
    sql = "INSERT INTO main.%s (%s) SELECT %s FROM src.%s s" % (
        qi(table),
        col_list,
        src_col_list,
        qi(table),
    )
    if where:
        sql += " WHERE " + where

    before = conn.total_changes
    conn.execute(sql, params)
    return conn.total_changes - before


def finalize_db(conn):
    """收尾：切回普通日志 -> VACUUM -> WAL 模式，并尽量清空 WAL。"""
    # 先分离只读源库，否则 VACUUM 会报 attempt to write a readonly database
    attached = [r[1] for r in conn.execute("PRAGMA database_list").fetchall()]
    if "src" in attached:
        conn.execute("DETACH DATABASE src")

    conn.execute("PRAGMA journal_mode = DELETE")
    conn.execute("VACUUM")
    conn.execute("PRAGMA journal_mode = WAL")
    conn.execute("PRAGMA synchronous = NORMAL")
    try:
        conn.execute("PRAGMA wal_checkpoint(TRUNCATE)").fetchone()
    except sqlite3.Error:
        pass


# ---------------------------------------------------------------------------
# 脱敏
# ---------------------------------------------------------------------------
SENSITIVE_KEY_RE = re.compile(
    r"(?i)(password|passwd|pwd|secret|token|api[_-]?key|apikey|sessdata|"
    r"bili_jct|dedeuserid|access_key|refresh_token|private_key|authorization|"
    r"credential|sso)"
)
SENSITIVE_SETTING_NAME_RE = re.compile(
    r"(?i)(cookie|sessdata|bili_jct|dedeuserid|passw|secret|token|api[_-]?key|"
    r"apikey|credential|private[_-]?key|sso|(^|_)auth($|_)|proxy_auth|"
    r"密码|令牌|密钥|凭据)"
)
SENSITIVE_COLUMN_RE = re.compile(
    r"(?i)(password|passwd|pwd|secret|token|cookie|api[_-]?key|credential|"
    r"sessdata|bili_jct|dedeuserid)"
)

# JSON 字符串字段："password": "..."
JSON_STR_FIELD_RE = re.compile(r'"((?:[^"\\]|\\.)*)"\s*:\s*"(?:[^"\\]|\\.)*"')
# URL / 表单 / Cookie 字符串中的常见 Cookie 名
COOKIE_KV_RE = re.compile(
    r"(?i)\b(SESSDATA|bili_jct|DedeUserID(?:__ckMd5)?|access_key|"
    r"refresh_token|csrf_token|csrf)\b(\s*[=:]\s*)([\"']?)([^;\s,\"'\t&]+)\3"
)
# Netscape cookie 文件格式：domain\tflag\tpath\tsecure\texpiry\tname\tvalue
NETSCAPE_COOKIE_RE = re.compile(
    r"(?im)(\t(?:SESSDATA|bili_jct|DedeUserID(?:__ckMd5)?|access_key|"
    r"refresh_token|csrf_token|csrf)\t)([^\t\r\n]+)"
)
URL_CRED_RE = re.compile(r"(?i)(\b[a-z][a-z0-9+.\-]*://[^/\s:@]+:)([^/\s@]+)(@)")
BEARER_RE = re.compile(r"(?i)\b(bearer\s+)([A-Za-z0-9._~+/=\-]{8,})")
PEM_RE = re.compile(
    r"-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?-----END [A-Z0-9 ]*PRIVATE KEY-----",
    re.S,
)
KV_SECRET_RE = re.compile(
    r"(?i)\b([A-Za-z0-9_.\-]*(?:password|passwd|pwd|secret|token|api[_-]?key|"
    r"apikey|sessdata|bili_jct|dedeuserid|access_key|refresh_token|private_key|"
    r"sso_secret)[A-Za-z0-9_.\-]*)(\s*[=:]\s*)([\"']?)([^\s;&,\"\'\}\]]+)\3"
)


def _repl_json_field(match):
    key = match.group(1)
    if SENSITIVE_KEY_RE.search(key):
        return '"%s": "%s"' % (key, REDACTED)
    return match.group(0)


def _repl_cookie_kv(match):
    quote = match.group(3)
    return match.group(1) + match.group(2) + quote + REDACTED + quote


def _repl_keep_group_one(match):
    return match.group(1) + REDACTED


def _repl_url_cred(match):
    return match.group(1) + REDACTED + match.group(3)


def scrub_text(value):
    """对任意文本值做内嵌凭据清洗，返回 (新值, 替换次数)。"""
    if not isinstance(value, str) or value == "":
        return value, 0

    current = value
    total = 0
    transforms = (
        (PEM_RE, REDACTED),
        (JSON_STR_FIELD_RE, _repl_json_field),
        (NETSCAPE_COOKIE_RE, _repl_keep_group_one),
        (COOKIE_KV_RE, _repl_cookie_kv),
        (URL_CRED_RE, _repl_url_cred),
        (BEARER_RE, _repl_keep_group_one),
        (KV_SECRET_RE, _repl_cookie_kv),
    )
    for pattern, repl in transforms:
        new_value, count = pattern.subn(repl, current)
        if new_value != current:
            current = new_value
            total += count
    return current, total


def add_redaction(records, table, row_key, column, reason):
    records.append(
        {
            "table": table,
            "row_key": row_key,
            "column": column,
            "reason": reason,
        }
    )


def redact_settings(conn, records):
    """settings.name 命中敏感词整值替换；其余值清洗内嵌 Cookie/Token/密码。"""
    if not table_exists(conn, "main", "settings"):
        return
    cols = table_columns(conn, "main", "settings")
    if "value" not in cols or "name" not in cols:
        return
    id_select = "id" if "id" in cols else "rowid"
    rows = conn.execute(
        "SELECT %s, %s, %s FROM main.settings ORDER BY %s"
        % (qi(id_select), qi("name"), qi("value"), qi(id_select))
    ).fetchall()

    for row_id, name, value in rows:
        if value is None:
            continue
        text = value if isinstance(value, str) else str(value)
        if text == REDACTED:
            continue
        name_text = "" if name is None else str(name)
        row_key = "id=%s,name=%s" % (row_id, name_text)

        if name_text and SENSITIVE_SETTING_NAME_RE.search(name_text) and text != "":
            conn.execute(
                "UPDATE main.settings SET %s = ? WHERE %s = ?"
                % (qi("value"), qi(id_select)),
                (REDACTED, row_id),
            )
            add_redaction(records, "settings", row_key, "value", "敏感配置项整值脱敏")
            continue

        new_value, hits = scrub_text(text)
        if new_value != text:
            conn.execute(
                "UPDATE main.settings SET %s = ? WHERE %s = ?"
                % (qi("value"), qi(id_select)),
                (new_value, row_id),
            )
            add_redaction(
                records,
                "settings",
                row_key,
                "value",
                "内嵌敏感片段已替换为 REDACTED（%d 处）" % hits,
            )


def redact_sensitive_columns(conn, records):
    """扫描所有样本表的敏感列（password / token / secret 等）并整值脱敏。"""
    for table in dest_tables(conn):
        cols = table_columns(conn, "main", table)
        sensitive_cols = [c for c in cols if SENSITIVE_COLUMN_RE.search(c)]
        if not sensitive_cols:
            continue

        if "id" in cols:
            key_col = "id"
        elif "mid" in cols:
            key_col = "mid"
        else:
            key_col = "rowid"

        select_cols = [qi(key_col)] + [qi(c) for c in sensitive_cols]
        rows = conn.execute(
            "SELECT %s FROM main.%s ORDER BY %s"
            % (", ".join(select_cols), qi(table), qi(key_col))
        ).fetchall()
        for row in rows:
            row_id = row[0]
            for idx, col in enumerate(sensitive_cols, start=1):
                value = row[idx]
                if value is None:
                    continue
                text = value if isinstance(value, str) else str(value)
                if text == REDACTED or text == "":
                    continue
                conn.execute(
                    "UPDATE main.%s SET %s = ? WHERE %s = ?"
                    % (qi(table), qi(col), qi(key_col)),
                    (REDACTED, row_id),
                )
                add_redaction(
                    records,
                    table,
                    "%s=%s" % (key_col, row_id),
                    col,
                    "敏感列整值脱敏",
                )


def redact_database(conn):
    """执行全部脱敏并返回脱敏清单。"""
    records = []
    redact_settings(conn, records)
    redact_sensitive_columns(conn, records)
    return records


# ---------------------------------------------------------------------------
# 主库 videos 分层抽样
# ---------------------------------------------------------------------------
def add_video_ids(conn, ids):
    existing = set(
        r[0] for r in conn.execute("SELECT id FROM temp._sample_video_ids").fetchall()
    )
    added = 0
    for video_id in ids:
        if video_id is None:
            continue
        vid = intval(video_id, -1)
        if vid < 0 or vid in existing:
            continue
        conn.execute(
            "INSERT OR IGNORE INTO temp._sample_video_ids(id) VALUES (?)", (vid,)
        )
        existing.add(vid)
        added += 1
    return added


def fetch_ids(conn, sql, params=()):
    return [r[0] for r in conn.execute(sql, params).fetchall()]


def init_sample_temp_tables(conn):
    conn.execute("CREATE TEMP TABLE _sample_video_ids (id INTEGER PRIMARY KEY)")
    conn.execute(
        "CREATE TEMP TABLE _sample_video_parts ("
        "video_id INTEGER NOT NULL, cid INTEGER NOT NULL, PRIMARY KEY(video_id, cid))"
    )
    conn.execute("CREATE TEMP TABLE _sample_cids (cid INTEGER PRIMARY KEY)")
    conn.execute("CREATE TEMP TABLE _sample_partless_videos (id INTEGER PRIMARY KEY)")


def select_sample_videos(conn, stats):
    """按 4 个分层桶抽取约 200 个代表性视频 ID。"""
    # 1) 最新 60 条（按 pubtime 倒序，可命中 idx_videos_pubtime）
    ids = fetch_ids(
        conn,
        "SELECT id FROM src.videos "
        "WHERE id NOT IN (SELECT id FROM temp._sample_video_ids) "
        "ORDER BY pubtime DESC, id DESC LIMIT ?",
        (LATEST_VIDEO_LIMIT,),
    )
    added = add_video_ids(conn, ids)
    stats["最新视频"] = {"limit": LATEST_VIDEO_LIMIT, "picked": added}

    # 2) 多分片（多 P）视频 50 条：按分片数由少到多挑，避免超长合集撑爆样本体积
    if table_exists(conn, "src", "video_parts"):
        ids = fetch_ids(
            conn,
            "SELECT vp.video_id FROM src.video_parts vp "
            "JOIN src.videos v ON v.id = vp.video_id "
            "WHERE vp.video_id NOT IN (SELECT id FROM temp._sample_video_ids) "
            "GROUP BY vp.video_id HAVING COUNT(*) > 1 "
            "ORDER BY COUNT(*) ASC, vp.video_id DESC LIMIT ?",
            (MULTI_PART_VIDEO_LIMIT,),
        )
        added = add_video_ids(conn, ids)
        stats["多分片视频"] = {"limit": MULTI_PART_VIDEO_LIMIT, "picked": added}

    # 3) 软删除 / 失效 / 冻结 / 异常 attr / 非普通 type 视频 40 条
    ids = fetch_ids(
        conn,
        "SELECT id FROM src.videos "
        "WHERE id NOT IN (SELECT id FROM temp._sample_video_ids) "
        "AND (COALESCE(deleted_at, '') <> '' "
        "     OR COALESCE(invalid, 0) <> 0 "
        "     OR COALESCE(frozen, 0) <> 0 "
        "     OR COALESCE(attr, 0) <> 0 "
        "     OR COALESCE(type, 2) <> 2) "
        "ORDER BY id DESC LIMIT ?",
        (ABNORMAL_VIDEO_LIMIT,),
    )
    added = add_video_ids(conn, ids)
    stats["失效/异常视频"] = {"limit": ABNORMAL_VIDEO_LIMIT, "picked": added}

    # 4) 有 mobile_download_path 或有弹幕的视频 50 条
    picked_4 = 0
    if table_exists(conn, "src", "video_parts"):
        ids = fetch_ids(
            conn,
            "SELECT vp.video_id FROM src.video_parts vp "
            "JOIN src.videos v ON v.id = vp.video_id "
            "WHERE vp.video_id NOT IN (SELECT id FROM temp._sample_video_ids) "
            "AND vp.mobile_download_path IS NOT NULL "
            "AND vp.mobile_download_path <> '' "
            "GROUP BY vp.video_id ORDER BY vp.video_id DESC LIMIT ?",
            (DOWNLOAD_OR_DANMAKU_VIDEO_LIMIT,),
        )
        picked_4 += add_video_ids(conn, ids)

    if picked_4 < DOWNLOAD_OR_DANMAKU_VIDEO_LIMIT and table_exists(
        conn, "src", "danmaku"
    ):
        # 借 danmaku(video_id) 索引按 video_id 步进取"确实有弹幕"的视频，
        # 避免对 960 万行做全表 DISTINCT / GROUP BY。
        need = DOWNLOAD_OR_DANMAKU_VIDEO_LIMIT - picked_4
        last_vid = -1
        guard = 0
        while need > 0 and guard < 50:
            guard += 1
            rows = conn.execute(
                "SELECT DISTINCT video_id FROM src.danmaku "
                "WHERE video_id > ? ORDER BY video_id LIMIT ?",
                (last_vid, max(need * 2, 100)),
            ).fetchall()
            if not rows:
                break
            candidates = []
            for (vid,) in rows:
                vid = intval(vid, -1)
                if vid < 0:
                    continue
                if vid > last_vid:
                    last_vid = vid
                if not conn.execute(
                    "SELECT 1 FROM src.videos WHERE id = ? LIMIT 1", (vid,)
                ).fetchone():
                    continue
                candidates.append(vid)
                if len(candidates) >= need:
                    break
            added = add_video_ids(conn, candidates)
            picked_4 += added
            need -= added
            if len(rows) < max(need * 2, 100):
                break

    stats["有下载/弹幕视频"] = {
        "limit": DOWNLOAD_OR_DANMAKU_VIDEO_LIMIT,
        "picked": picked_4,
    }

    # 记录抽中视频的分片映射（供关联表与 danmaku 使用）
    if table_exists(conn, "src", "video_parts"):
        conn.execute(
            "INSERT OR IGNORE INTO temp._sample_video_parts(video_id, cid) "
            "SELECT vp.video_id, vp.cid FROM src.video_parts vp "
            "JOIN temp._sample_video_ids sv ON sv.id = vp.video_id "
            "WHERE vp.cid IS NOT NULL"
        )
    conn.execute(
        "INSERT OR IGNORE INTO temp._sample_cids(cid) "
        "SELECT DISTINCT cid FROM temp._sample_video_parts"
    )
    conn.execute(
        "INSERT OR IGNORE INTO temp._sample_partless_videos(id) "
        "SELECT id FROM temp._sample_video_ids "
        "WHERE id NOT IN (SELECT video_id FROM temp._sample_video_parts)"
    )

    stats["_total_videos"] = count_rows(conn, "temp", "_sample_video_ids")
    stats["_total_parts"] = count_rows(conn, "temp", "_sample_video_parts")
    stats["_total_cids"] = count_rows(conn, "temp", "_sample_cids")
    stats["_partless_videos"] = count_rows(conn, "temp", "_sample_partless_videos")


# ---------------------------------------------------------------------------
# 主库大表 / 关联表复制
# ---------------------------------------------------------------------------
def copy_danmaku(conn):
    """按 cid 用 ROW_NUMBER() 每分片最多抽 150 条；无分片记录的视频按 video_id 兜底。"""
    if not table_exists(conn, "src", "danmaku") or not table_exists(
        conn, "main", "danmaku"
    ):
        return 0

    src_cols = table_columns(conn, "src", "danmaku")
    dst_cols = table_columns(conn, "main", "danmaku")
    cols = [c for c in dst_cols if c in set(src_cols)]
    if not cols or "cid" not in src_cols:
        return 0

    outer_cols = ", ".join(qi(c) for c in cols)
    inner_cols = ", ".join("d.%s AS %s" % (qi(c), qi(c)) for c in cols)
    id_expr = "d.%s" % qi("id") if "id" in src_cols else "d.rowid"
    hash_expr = "((%s * 1103515245 + 12345) %% 2147483647)" % id_expr
    total = 0

    # 1) 有 video_parts.cid 的视频：按 cid 分区，每 cid 最多 150 条
    if count_rows(conn, "temp", "_sample_cids") > 0:
        sql = (
            "INSERT INTO main.%s (%s) "
            "SELECT %s FROM ("
            "SELECT %s, ROW_NUMBER() OVER (PARTITION BY d.%s ORDER BY %s) AS _rn "
            "FROM temp._sample_cids sc CROSS JOIN src.%s d "
            "WHERE d.%s = sc.cid"
            ") WHERE _rn <= ?"
            % (
                qi("danmaku"),
                outer_cols,
                outer_cols,
                inner_cols,
                qi("cid"),
                hash_expr,
                qi("danmaku"),
                qi("cid"),
            )
        )
        before = conn.total_changes
        conn.execute(sql, (DANMAKU_PER_CID_LIMIT,))
        total += conn.total_changes - before

    # 2) 无 video_parts 记录的视频：兜底按 video_id + cid 分区
    if (
        count_rows(conn, "temp", "_sample_partless_videos") > 0
        and "video_id" in src_cols
    ):
        sql = (
            "INSERT INTO main.%s (%s) "
            "SELECT %s FROM ("
            "SELECT %s, ROW_NUMBER() OVER ("
            "PARTITION BY d.%s, d.%s ORDER BY %s) AS _rn "
            "FROM temp._sample_partless_videos pv CROSS JOIN src.%s d "
            "WHERE d.%s = pv.id"
            ") WHERE _rn <= ?"
            % (
                qi("danmaku"),
                outer_cols,
                outer_cols,
                inner_cols,
                qi("video_id"),
                qi("cid"),
                hash_expr,
                qi("danmaku"),
                qi("video_id"),
            )
        )
        before = conn.total_changes
        conn.execute(sql, (DANMAKU_PER_CID_LIMIT,))
        total += conn.total_changes - before

    return total


def copy_danmaku_files(conn):
    """danmaku_files 按抽中视频 / cid 过滤。"""
    if not table_exists(conn, "src", "danmaku_files"):
        return 0
    src_cols = table_columns(conn, "src", "danmaku_files")
    conds = []
    if "video_id" in src_cols:
        conds.append('s."video_id" IN (SELECT id FROM temp._sample_video_ids)')
    if "cid" in src_cols:
        conds.append('s."cid" IN (SELECT cid FROM temp._sample_cids)')
    if not conds:
        return 0
    return copy_table(conn, "danmaku_files", " OR ".join(conds))


def copy_upper(conn):
    """upper 小表全量；数据量大时只保留抽中视频的 UP 主。"""
    if not table_exists(conn, "src", "upper"):
        return 0
    total = count_rows(conn, "src", "upper")
    if total <= SMALL_TABLE_THRESHOLD:
        return copy_table(conn, "upper")
    return copy_table(
        conn,
        "upper",
        's."mid" IN (SELECT upper_id FROM main.videos WHERE upper_id IS NOT NULL)',
    )


def copy_covers(conn):
    """covers / coverables：小表全量，大表按抽中视频 / 收藏夹 / 已保留 coverables 过滤。"""
    copied = {"coverables": 0, "covers": 0}

    if table_exists(conn, "src", "coverables"):
        total = count_rows(conn, "src", "coverables")
        if total <= SMALL_TABLE_THRESHOLD:
            copied["coverables"] = copy_table(conn, "coverables")
        else:
            src_cols = table_columns(conn, "src", "coverables")
            if "coverable_id" in src_cols:
                conds = [
                    's."coverable_id" IN (SELECT id FROM temp._sample_video_ids)'
                ]
                if table_exists(conn, "main", "favorite_lists"):
                    conds.append(
                        's."coverable_id" IN (SELECT id FROM main.favorite_lists)'
                    )
                if table_exists(conn, "main", "upper"):
                    conds.append('s."coverable_id" IN (SELECT mid FROM main.upper)')
                copied["coverables"] = copy_table(
                    conn, "coverables", " OR ".join(conds)
                )

    if table_exists(conn, "src", "covers"):
        total = count_rows(conn, "src", "covers")
        if total <= SMALL_TABLE_THRESHOLD:
            copied["covers"] = copy_table(conn, "covers")
        elif table_exists(conn, "main", "coverables") and table_exists(
            conn, "main", "covers"
        ):
            cover_cols = table_columns(conn, "src", "covers")
            if "id" in cover_cols:
                copied["covers"] = copy_table(
                    conn,
                    "covers",
                    's."id" IN (SELECT cover_id FROM main.coverables)',
                )

    return copied


def copy_unknown_tables(conn, copied):
    """兜底处理以后新增、未在已知清单中的表：带 video_id 按视频过滤，小表全量。"""
    handled = set(EMPTY_ONLY_TABLES) | set(FULL_COPY_TABLES) | set(VIDEO_SCOPED_TABLES)
    handled.update(
        {"videos", "danmaku", "upper", "covers", "coverables", "danmaku_files"}
    )
    for table in source_tables(conn):
        if table in handled or not table_exists(conn, "main", table):
            continue
        src_cols = table_columns(conn, "src", table)
        dst_cols = table_columns(conn, "main", table)
        if "video_id" in src_cols and "video_id" in dst_cols:
            copied[table] = copy_table(
                conn,
                table,
                's."video_id" IN (SELECT id FROM temp._sample_video_ids)',
            )
            continue
        total = count_rows(conn, "src", table)
        if total <= SMALL_TABLE_THRESHOLD:
            copied[table] = copy_table(conn, table)
        else:
            copied[table] = 0
            print_step("  [警告] 未知大表 %s (%d 行) 未抽样，已保留空结构" % (table, total))


def read_main_video_ids(path):
    # 样本库已关闭写入并稳定，immutable=1 可避免在最终文件旁生成 -wal/-shm
    conn = sqlite3.connect(
        "file:%s?mode=ro&immutable=1" % uri_path(path), uri=True
    )
    try:
        rows = conn.execute("SELECT id FROM videos ORDER BY id").fetchall()
        return [int(r[0]) for r in rows]
    finally:
        conn.close()


def build_main_sample(backup, dest_path):
    print_step("[1/2] 生成主库样本：%s" % backup)
    conn = create_dest_conn(dest_path)
    try:
        attach_source(conn, backup)
        if not table_exists(conn, "src", "videos"):
            raise RuntimeError("主库备份缺少 videos 表：%s" % backup)

        created, post_objects = init_schema(conn)
        print_step("  按真实 DDL 初始化 %d 张表" % len(created))

        init_sample_temp_tables(conn)
        sample_stats = {}
        select_sample_videos(conn, sample_stats)
        if "多分片视频" not in sample_stats:
            sample_stats["多分片视频"] = {"limit": MULTI_PART_VIDEO_LIMIT, "picked": 0}
        print_step(
            "  视频抽样：共 %d 条（最新 %d / 多分片 %d / 异常 %d / 有下载或弹幕 %d）"
            % (
                sample_stats.get("_total_videos", 0),
                sample_stats.get("最新视频", {}).get("picked", 0),
                sample_stats.get("多分片视频", {}).get("picked", 0),
                sample_stats.get("失效/异常视频", {}).get("picked", 0),
                sample_stats.get("有下载/弹幕视频", {}).get("picked", 0),
            )
        )
        print_step(
            "  分片映射：%d 个分片 / %d 个 cid / %d 个无分片视频"
            % (
                sample_stats.get("_total_parts", 0),
                sample_stats.get("_total_cids", 0),
                sample_stats.get("_partless_videos", 0),
            )
        )

        copied = {}
        conn.execute("BEGIN")
        try:
            for table in FULL_COPY_TABLES:
                copied[table] = copy_table(conn, table)

            copied["videos"] = copy_table(
                conn,
                "videos",
                's."id" IN (SELECT id FROM temp._sample_video_ids)',
            )

            for table in VIDEO_SCOPED_TABLES:
                copied[table] = copy_table(
                    conn,
                    table,
                    's."video_id" IN (SELECT id FROM temp._sample_video_ids)',
                )

            copied["danmaku_files"] = copy_danmaku_files(conn)
            copied["upper"] = copy_upper(conn)
            copied.update(copy_covers(conn))
            copied["danmaku"] = copy_danmaku(conn)
            copy_unknown_tables(conn, copied)
            conn.execute("COMMIT")
        except BaseException:
            conn.execute("ROLLBACK")
            raise

        conn.execute("BEGIN")
        try:
            redactions = redact_database(conn)
            conn.execute("COMMIT")
        except BaseException:
            conn.execute("ROLLBACK")
            raise
        print_step("  脱敏处理 %d 处敏感项" % len(redactions))

        conn.execute("BEGIN")
        try:
            apply_post_objects(conn, post_objects)
            conn.execute("COMMIT")
        except BaseException:
            conn.execute("ROLLBACK")
            raise

        integrity = conn.execute("PRAGMA main.quick_check").fetchone()[0]
        if integrity != "ok":
            print_step("  [警告] 主库样本 quick_check 非 ok：%s" % integrity)

        counts = {t: count_rows(conn, "main", t) for t in dest_tables(conn)}
        finalize_db(conn)
        conn.close()
        conn = None
        return {
            "counts": counts,
            "copied": copied,
            "sample_stats": sample_stats,
            "redactions": redactions,
            "integrity": integrity,
            "size": os.path.getsize(dest_path),
        }
    finally:
        if conn is not None:
            try:
                conn.close()
            except sqlite3.Error:
                pass


# ---------------------------------------------------------------------------
# 评论库跨库抽样
# ---------------------------------------------------------------------------
def extract_emote_keys(raw):
    """兼容旧版 {"[doge]": {...}} 与新版 ["[doge]"] 两种评论表情存储格式。"""
    if raw is None:
        return []
    if isinstance(raw, (bytes, bytearray)):
        raw = raw.decode("utf-8", "ignore")
    if not isinstance(raw, str):
        return []
    text = raw.strip()
    if not text or text in ("[]", "{}", "null"):
        return []
    try:
        data = json.loads(text)
    except (TypeError, ValueError):
        return []

    keys = []
    if isinstance(data, list):
        for item in data:
            if isinstance(item, str):
                keys.append(item)
            elif isinstance(item, dict):
                keys.extend(str(k) for k in item.keys())
    elif isinstance(data, dict):
        keys.extend(str(k) for k in data.keys())
    return [k for k in keys if k]


def query_comment_rows(conn, all_cols, where_sql, params):
    col_sql = ", ".join("c." + qi(c) for c in all_cols)
    cur = conn.execute(
        "SELECT %s FROM src.%s c %s" % (col_sql, qi("comments"), where_sql),
        params,
    )
    return [dict(zip(all_cols, row)) for row in cur.fetchall()]


def close_comment_ancestors(conn, video_id, selected, all_cols):
    """补齐被抽中评论的 root / parent 祖先链，尽量保留楼中楼关联。"""
    for _ in range(12):
        needed = set()
        for row in selected.values():
            rpid = intval(row.get("rpid"), -1)
            root = intval(row.get("root"))
            parent = intval(row.get("parent"))
            if root > 0 and root not in selected:
                needed.add(root)
            if parent > 0 and parent not in selected and parent != rpid:
                needed.add(parent)
        if not needed:
            break

        ids = sorted(needed)
        fetched = []
        for i in range(0, len(ids), 400):
            chunk = ids[i : i + 400]
            placeholders = ",".join("?" for _ in chunk)
            fetched.extend(
                query_comment_rows(
                    conn,
                    all_cols,
                    'WHERE c."video_id" = ? AND c."rpid" IN (%s)' % placeholders,
                    [video_id] + chunk,
                )
            )
        added = 0
        for row in fetched:
            rpid = intval(row.get("rpid"), -1)
            if rpid > 0 and rpid not in selected:
                selected[rpid] = row
                added += 1
        if added == 0:
            break
    return selected


def trim_comments(selected, target):
    """超出上限时优先剔除低赞子评论，但保护仍被其他评论引用的 root/parent。"""
    while len(selected) > target:
        protected = set()
        for row in selected.values():
            rpid = intval(row.get("rpid"), -1)
            root = intval(row.get("root"))
            parent = intval(row.get("parent"))
            if root > 0 and root in selected:
                protected.add(root)
            if parent > 0 and parent in selected and parent != rpid:
                protected.add(parent)

        removable = [
            row
            for row in selected.values()
            if intval(row.get("rpid"), -1) not in protected
        ]
        if not removable:
            removable = list(selected.values())
        victim = min(
            removable,
            key=lambda row: (
                0 if intval(row.get("root")) > 0 else 1,
                intval(row.get("like")),
                intval(row.get("is_top")),
                intval(row.get("id")),
            ),
        )
        selected.pop(intval(victim.get("rpid"), -1), None)
    return selected


def select_comments_for_video(conn, video_id, all_cols):
    """单个视频最多 120 条：优先顶层评论 + 其楼中楼回复，并补齐祖先链。"""
    target = COMMENTS_PER_VIDEO_LIMIT
    reserve = 10

    top_rows = query_comment_rows(
        conn,
        all_cols,
        'WHERE c."video_id" = ? AND c."root" = 0 '
        'ORDER BY c."is_top" DESC, c."like" DESC, c."id" DESC LIMIT ?',
        (video_id, target),
    )

    selected = {}
    if top_rows:
        for row in top_rows[: min(60, target)]:
            selected[intval(row.get("rpid"), -1)] = row
        roots = [
            rpid
            for rpid, row in selected.items()
            if rpid > 0 and intval(row.get("root")) == 0
        ]
        reply_budget = max(0, target - reserve - len(selected))
        if roots and reply_budget > 0:
            placeholders = ",".join("?" for _ in roots)
            replies = query_comment_rows(
                conn,
                all_cols,
                'WHERE c."video_id" = ? AND c."root" IN (%s) '
                'ORDER BY c."like" DESC, c."id" DESC LIMIT ?' % placeholders,
                [video_id] + roots + [reply_budget],
            )
            for row in replies:
                rpid = intval(row.get("rpid"), -1)
                if rpid > 0:
                    selected.setdefault(rpid, row)
    else:
        # 极端数据：只有 root != 0 的孤儿评论时，按点赞兜底取样，后续补齐祖先
        orphans = query_comment_rows(
            conn,
            all_cols,
            'WHERE c."video_id" = ? ORDER BY c."like" DESC, c."id" DESC LIMIT ?',
            (video_id, max(1, target - reserve)),
        )
        for row in orphans:
            rpid = intval(row.get("rpid"), -1)
            if rpid > 0:
                selected.setdefault(rpid, row)

    selected = close_comment_ancestors(conn, video_id, selected, all_cols)
    selected = trim_comments(selected, target)

    # 空余名额先用更多顶层评论补齐（顶层评论数量足够时即可填满）
    if len(selected) < target:
        for row in top_rows:
            if len(selected) >= target:
                break
            rpid = intval(row.get("rpid"), -1)
            if rpid > 0 and rpid not in selected:
                selected[rpid] = row

    # 仍不足时，再从已选顶层评论的楼中楼里补回复
    if len(selected) < target:
        roots = [
            rpid
            for rpid, row in selected.items()
            if rpid > 0 and intval(row.get("root")) == 0
        ]
        if roots:
            placeholders = ",".join("?" for _ in roots)
            more_replies = query_comment_rows(
                conn,
                all_cols,
                'WHERE c."video_id" = ? AND c."root" IN (%s) '
                'ORDER BY c."like" DESC, c."id" DESC LIMIT ?' % placeholders,
                [video_id] + roots + [target],
            )
            for row in more_replies:
                if len(selected) >= target:
                    break
                rpid = intval(row.get("rpid"), -1)
                if rpid > 0 and rpid not in selected:
                    selected[rpid] = row

    selected = close_comment_ancestors(conn, video_id, selected, all_cols)
    selected = trim_comments(selected, target)
    return list(selected.values())


def copy_comment_users(conn):
    """仅复制被抽中评论实际引用到的 mid；用临时表作为驱动表走主键查找。"""
    if not table_exists(conn, "src", "comment_users") or not table_exists(
        conn, "main", "comment_users"
    ):
        return 0
    if count_rows(conn, "temp", "_sample_mids") == 0:
        return 0

    src_cols = table_columns(conn, "src", "comment_users")
    dst_cols = table_columns(conn, "main", "comment_users")
    cols = [c for c in dst_cols if c in set(src_cols)]
    if not cols:
        return 0

    dst_list = ", ".join(qi(c) for c in cols)
    src_list = ", ".join("cu." + qi(c) for c in cols)
    sql = (
        "INSERT INTO main.%s (%s) SELECT %s "
        "FROM temp._sample_mids m CROSS JOIN src.%s cu "
        "WHERE cu.%s = m.mid"
        % (qi("comment_users"), dst_list, src_list, qi("comment_users"), qi("mid"))
    )
    before = conn.total_changes
    conn.execute(sql)
    return conn.total_changes - before


def copy_emotes(conn, emote_hits):
    """优先复制评论用到的表情包，再按原表顺序补齐至最多 3000 条。"""
    if not table_exists(conn, "src", "emotes") or not table_exists(
        conn, "main", "emotes"
    ):
        return 0, 0

    if emote_hits:
        conn.executemany(
            "INSERT OR REPLACE INTO temp._sample_emote_texts(text, hits) VALUES (?, ?)",
            sorted(emote_hits.items()),
        )

    src_cols = table_columns(conn, "src", "emotes")
    dst_cols = table_columns(conn, "main", "emotes")
    cols = [c for c in dst_cols if c in set(src_cols)]
    if not cols:
        return 0, 0

    dst_list = ", ".join(qi(c) for c in cols)
    src_list = ", ".join("e." + qi(c) for c in cols)
    if "text" in src_cols:
        sql = (
            "INSERT INTO main.%s (%s) SELECT %s "
            "FROM src.%s e "
            "LEFT JOIN temp._sample_emote_texts t ON t.text = e.%s "
            "ORDER BY (t.text IS NULL) ASC, COALESCE(t.hits, 0) DESC, e.%s ASC "
            "LIMIT ?"
            % (
                qi("emotes"),
                dst_list,
                src_list,
                qi("emotes"),
                qi("text"),
                qi("id"),
            )
        )
    else:
        sql = (
            "INSERT INTO main.%s (%s) SELECT %s FROM src.%s e ORDER BY e.%s ASC LIMIT ?"
            % (qi("emotes"), dst_list, src_list, qi("emotes"), qi("id"))
        )

    before = conn.total_changes
    conn.execute(sql, (EMOTES_TOTAL_LIMIT,))
    total = conn.total_changes - before

    used_copied = 0
    if emote_hits and "text" in dst_cols:
        used_copied = conn.execute(
            'SELECT COUNT(*) FROM main.%s e WHERE e.%s IN '
            "(SELECT text FROM temp._sample_emote_texts)"
            % (qi("emotes"), qi("text"))
        ).fetchone()[0]
    return total, used_copied


def build_comments_sample(comments_backup, main_sample_path, dest_path):
    print_step("[2/2] 生成评论库样本：%s" % comments_backup)
    video_ids = read_main_video_ids(main_sample_path)
    print_step("  依据主库样本视频 ID：%d 个" % len(video_ids))

    conn = create_dest_conn(dest_path)
    try:
        attach_source(conn, comments_backup)
        if not table_exists(conn, "src", "comments"):
            raise RuntimeError("评论库备份缺少 comments 表：%s" % comments_backup)

        created, post_objects = init_schema(conn, table_filter=COMMENTS_TABLES)
        print_step("  按真实 DDL 初始化 %d 张表" % len(created))

        all_cols = table_columns(conn, "src", "comments")
        dst_cols = table_columns(conn, "main", "comments")
        insert_cols = [c for c in dst_cols if c in set(all_cols)]
        required = ("id", "rpid", "video_id", "root", "parent", "like", "is_top")
        missing = [c for c in required if c not in all_cols]
        if missing:
            raise RuntimeError("comments 表缺少必要列：%s" % ", ".join(missing))

        insert_sql = "INSERT OR IGNORE INTO main.%s (%s) VALUES (%s)" % (
            qi("comments"),
            ", ".join(qi(c) for c in insert_cols),
            ", ".join("?" for _ in insert_cols),
        )

        conn.execute("CREATE TEMP TABLE _sample_mids (mid INTEGER PRIMARY KEY)")
        conn.execute(
            "CREATE TEMP TABLE _sample_emote_texts ("
            "text TEXT PRIMARY KEY, hits INTEGER NOT NULL)"
        )

        comment_total = 0
        videos_with_comments = 0
        max_per_video = 0
        mids = set()
        emote_hits = {}
        user_total = 0
        emote_total = 0
        emote_used_copied = 0

        conn.execute("BEGIN")
        try:
            for video_id in video_ids:
                rows = select_comments_for_video(conn, video_id, all_cols)
                if not rows:
                    continue
                if len(rows) > COMMENTS_PER_VIDEO_LIMIT:
                    raise RuntimeError(
                        "视频 %s 抽中评论 %d 条，超过上限 %d"
                        % (video_id, len(rows), COMMENTS_PER_VIDEO_LIMIT)
                    )
                videos_with_comments += 1
                max_per_video = max(max_per_video, len(rows))

                values = []
                for row in rows:
                    values.append(tuple(row.get(c) for c in insert_cols))
                    mid = intval(row.get("mid"))
                    if mid > 0:
                        mids.add(mid)
                    for key in extract_emote_keys(row.get("emotes")):
                        emote_hits[key] = emote_hits.get(key, 0) + 1

                before = conn.total_changes
                conn.executemany(insert_sql, values)
                comment_total += conn.total_changes - before

            if mids:
                conn.executemany(
                    "INSERT OR IGNORE INTO temp._sample_mids(mid) VALUES (?)",
                    [(mid,) for mid in sorted(mids)],
                )
            user_total = copy_comment_users(conn)
            emote_total, emote_used_copied = copy_emotes(conn, emote_hits)
            conn.execute("COMMIT")
        except BaseException:
            conn.execute("ROLLBACK")
            raise

        conn.execute("BEGIN")
        try:
            apply_post_objects(conn, post_objects)
            conn.execute("COMMIT")
        except BaseException:
            conn.execute("ROLLBACK")
            raise

        integrity = conn.execute("PRAGMA main.quick_check").fetchone()[0]
        if integrity != "ok":
            print_step("  [警告] 评论库样本 quick_check 非 ok：%s" % integrity)

        counts = {t: count_rows(conn, "main", t) for t in dest_tables(conn)}
        finalize_db(conn)
        conn.close()
        conn = None
        return {
            "counts": counts,
            "video_ids": len(video_ids),
            "videos_with_comments": videos_with_comments,
            "max_per_video": max_per_video,
            "comment_total": comment_total,
            "user_total": user_total,
            "referenced_mids": len(mids),
            "emote_total": emote_total,
            "emote_used_keys": len(emote_hits),
            "emote_used_copied": emote_used_copied,
            "integrity": integrity,
            "size": os.path.getsize(dest_path),
        }
    finally:
        if conn is not None:
            try:
                conn.close()
            except sqlite3.Error:
                pass


# ---------------------------------------------------------------------------
# 拆分标记与输出报告
# ---------------------------------------------------------------------------
def read_table_counts(path, tables):
    # immutable=1：只读取已完成的样本文件，不在输出目录留下 -wal/-shm 侧车文件
    conn = sqlite3.connect(
        "file:%s?mode=ro&immutable=1" % uri_path(path), uri=True
    )
    try:
        existing = set(
            r[0]
            for r in conn.execute(
                "SELECT name FROM sqlite_master WHERE type='table'"
            ).fetchall()
        )
        counts = {}
        for table in tables:
            if table in existing:
                counts[table] = conn.execute(
                    "SELECT COUNT(*) FROM main.%s" % qi(table)
                ).fetchone()[0]
            else:
                counts[table] = 0
        return counts
    finally:
        conn.close()


def write_marker(marker_path, main_sample_path, comments_sample_path):
    marker = {
        "created_at": datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
        "source": os.path.abspath(main_sample_path),
        "target": os.path.abspath(comments_sample_path),
        "tables": read_table_counts(main_sample_path, COMMENTS_TABLES),
        "copied": read_table_counts(comments_sample_path, COMMENTS_TABLES),
    }
    with open(marker_path, "w", encoding="utf-8") as fp:
        json.dump(marker, fp, ensure_ascii=False, indent=4)
        fp.write("\n")
    return marker


def print_redactions(records):
    print("\n=== 脱敏清单 ===")
    if not records:
        print("  （未发现需要脱敏的数据）")
        return
    limit = 200
    for rec in records[:limit]:
        print(
            "  - %s [%s].%s -> %s（%s）"
            % (
                rec["table"],
                rec["row_key"],
                rec["column"],
                REDACTED,
                rec["reason"],
            )
        )
    if len(records) > limit:
        print("  ... 其余 %d 条省略" % (len(records) - limit))
    print("  共脱敏 %d 处" % len(records))


def print_table_counts(title, counts):
    print("\n%s：" % title)
    for table in sorted(counts.keys()):
        print("  %-34s %10d" % (table, counts[table]))



def print_report(main_info, comments_info, marker_path):
    main_stats = main_info["sample_stats"]
    print("\n=== 抽样摘要 ===")
    print(
        "  主库 videos：%d 条（最新 %d / 多分片 %d / 异常 %d / 有下载或弹幕 %d）"
        % (
            main_stats.get("_total_videos", 0),
            main_stats.get("最新视频", {}).get("picked", 0),
            main_stats.get("多分片视频", {}).get("picked", 0),
            main_stats.get("失效/异常视频", {}).get("picked", 0),
            main_stats.get("有下载/弹幕视频", {}).get("picked", 0),
        )
    )
    print(
        "  主库分片：%d 个 video_parts / %d 个 cid；danmaku 样本 %d 条（每 cid 上限 %d）"
        % (
            main_stats.get("_total_parts", 0),
            main_stats.get("_total_cids", 0),
            main_info["counts"].get("danmaku", 0),
            DANMAKU_PER_CID_LIMIT,
        )
    )
    print(
        "  评论样本：%d 条，覆盖 %d/%d 个视频，单视频最多 %d 条（上限 %d）"
        % (
            comments_info["comment_total"],
            comments_info["videos_with_comments"],
            comments_info["video_ids"],
            comments_info["max_per_video"],
            COMMENTS_PER_VIDEO_LIMIT,
        )
    )
    print(
        "  comment_users：复制 %d 条（被抽中评论引用的不同 mid 共 %d 个）"
        % (comments_info["user_total"], comments_info["referenced_mids"])
    )
    print(
        "  emotes：复制 %d 条（评论用到的表情 key %d 个，样本命中的被引用表情 %d 条，总量上限 %d）"
        % (
            comments_info["emote_total"],
            comments_info["emote_used_keys"],
            comments_info["emote_used_copied"],
            EMOTES_TOTAL_LIMIT,
        )
    )

    print_redactions(main_info["redactions"])
    print_table_counts("database_sample.sqlite 表行数", main_info["counts"])
    print_table_counts("comments_sample.sqlite 表行数", comments_info["counts"])

    print("\n=== 输出文件 ===")
    for path, size in (
        (main_info["final_path"], main_info["final_size"]),
        (comments_info["final_path"], comments_info["final_size"]),
        (marker_path, os.path.getsize(marker_path)),
    ):
        print("  %s  %.2f MB (%d bytes)" % (path, size / 1024.0 / 1024.0, size))
    print("  拆分标记：%s" % marker_path)
    print(
        "  完整性检查：主库=%s / 评论库=%s"
        % (main_info["integrity"], comments_info["integrity"])
    )


def replace_file(src, dst):
    if os.path.exists(dst):
        os.remove(dst)
    for suffix in ("-wal", "-shm", "-journal"):
        sidecar = dst + suffix
        if os.path.exists(sidecar):
            os.remove(sidecar)
    os.replace(src, dst)



def run(main_backup, comments_backup, out_dir):
    main_backup = os.path.abspath(main_backup)
    comments_backup = os.path.abspath(comments_backup)
    out_dir = os.path.abspath(out_dir)

    for label, path in (("主库备份", main_backup), ("评论库备份", comments_backup)):
        if not os.path.isfile(path):
            raise RuntimeError("%s不存在：%s" % (label, path))

    os.makedirs(out_dir, exist_ok=True)
    main_out = os.path.join(out_dir, MAIN_SAMPLE_NAME)
    comments_out = os.path.join(out_dir, COMMENTS_SAMPLE_NAME)
    marker_path = os.path.join(out_dir, MARKER_NAME)

    input_realpaths = {os.path.realpath(main_backup), os.path.realpath(comments_backup)}
    for target in (main_out, comments_out, marker_path):
        if os.path.realpath(target) in input_realpaths:
            raise RuntimeError("输出路径与备份文件冲突，拒绝覆盖：%s" % target)

    # 预留足够空间再开始（样本约十几到几十 MB，留 256MB 安全余量）
    free_bytes = shutil.disk_usage(out_dir).free
    if free_bytes < 256 * 1024 * 1024:
        print_step(
            "  [警告] 输出目录剩余磁盘空间仅 %s，请确认足够容纳样本库"
            % human_size(free_bytes)
        )

    pid = os.getpid()
    tmp_main = os.path.join(out_dir, ".%s.building-%d" % (MAIN_SAMPLE_NAME, pid))
    tmp_comments = os.path.join(
        out_dir, ".%s.building-%d" % (COMMENTS_SAMPLE_NAME, pid)
    )

    try:
        main_info = build_main_sample(main_backup, tmp_main)
        # 评论抽样直接读取主库样本文件，确保跨库 video_id 严格一致
        comments_info = build_comments_sample(comments_backup, tmp_main, tmp_comments)

        replace_file(tmp_main, main_out)
        replace_file(tmp_comments, comments_out)
        main_info["final_path"] = main_out
        main_info["final_size"] = os.path.getsize(main_out)
        comments_info["final_path"] = comments_out
        comments_info["final_size"] = os.path.getsize(comments_out)

        write_marker(marker_path, main_out, comments_out)
        print_report(main_info, comments_info, marker_path)
    finally:
        for tmp_path in (tmp_main, tmp_comments):
            if os.path.exists(tmp_path):
                try:
                    os.remove(tmp_path)
                except OSError:
                    pass
            for suffix in ("-wal", "-shm", "-journal"):
                sidecar = tmp_path + suffix
                if os.path.exists(sidecar):
                    try:
                        os.remove(sidecar)
                    except OSError:
                        pass


def parse_args(argv=None):
    parser = argparse.ArgumentParser(
        description=(
            "为 Laravel -> Go 重构生成脱敏的小样本 SQLite 库"
            "（database_sample.sqlite / comments_sample.sqlite / comments-db-split.json）"
        )
    )
    parser.add_argument("--main-backup", required=True, help="主库 SQLite 备份文件路径")
    parser.add_argument(
        "--comments-backup", required=True, help="评论库 SQLite 备份文件路径"
    )
    parser.add_argument("--out-dir", required=True, help="样本库输出目录")
    return parser.parse_args(argv)


def main(argv=None):
    args = parse_args(argv)
    try:
        run(args.main_backup, args.comments_backup, args.out_dir)
    except Exception as exc:
        print("生成样本库失败：%s" % exc, file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())

