#!/usr/bin/env python3
"""E-Global Zone 구/현 백엔드 동작 비교 도구입니다.

구 서버(Laravel 6, PHP 7.2)와 현 서버(Laravel 13, PHP 8.6)를 podman 컨테이너로 동시에 띄우고
같은 요청을 보낸 뒤 상태 코드, 헤더, 본문, DB, 업로드 파일, 발송 메일을 비교합니다.
두 저장소는 읽기만 하며, 모든 작업은 작업 디렉터리의 복사본에서 수행합니다.

사용법:
    python3 compare.py               # up → run → down
    python3 compare.py up            # 환경 구성
    python3 compare.py run           # 비교 실행 (반복 가능)
    python3 compare.py run --only schedule
    python3 compare.py run --self-check   # 구 서버끼리 비교해 오탐 확인
    python3 compare.py down          # 컨테이너 제거

결과: <workdir>/report.md, <workdir>/report.json
"""

import argparse
import base64
import datetime as dt
import hashlib
import html
import http.client
import io
import json
import re
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
import zipfile
import zlib
from pathlib import Path
from zoneinfo import ZoneInfo

HERE = Path(__file__).resolve().parent
SEOUL = ZoneInfo("Asia/Seoul")

NETWORK = "egz-net"
MYSQL, MAIL, STUB = "egz-mysql", "egz-mail", "egz-stub"
CONTAINERS = ["egz-old-web", "egz-new-web", "egz-old-php", "egz-new-php", MYSQL, MAIL, STUB]
PORTS = {"old": 8881, "new": 8882}
MAIL_PORT = 8825
APP_DIR = "/var/www/html/E_Global_Zone"
DB_PASSWORD = "egz"

ADMIN_INITIAL = "Initial!123"
FOREIGN_INITIAL = "Foreign!123"
PASSWORD = "Passw0rd!x"
SEED_ZOOM_PW = "1111"
SEED_TIME = "2026-01-01 09:00:00"

# 비교 대상 업무 테이블과 정렬 기준
TABLES = {
    "admins": "id",
    "departments": "dept_id",
    "sections": "sect_id",
    "settings": "setting_date",
    "student_koreans": "std_kor_id",
    "restricted_student_koreans": "restrict_id",
    "student_foreigners": "std_for_id",
    "student_foreigners_contacts": "std_for_id",
    "work_student_foreigners": "work_list_id",
    "schedules": "sch_id",
    "reservations": "res_id",
    "schedules_result_imgs": "sch_id",
    "notices": "noti_id",
    "notices_imgs": "id",
}


# ---------------------------------------------------------------------------
# 공통 유틸
# ---------------------------------------------------------------------------

def log(message):
    """진행 상황을 출력합니다."""
    print(f"[compare] {message}", flush=True)


def run(args, stdin=None, check=True):
    """명령을 실행하고 표준 출력을 반환합니다.

    Raises:
        RuntimeError: check 가 참이고 명령이 실패했을 때 발생합니다.
    """
    result = subprocess.run(args, input=stdin, capture_output=True, text=True, errors="replace")
    if check and result.returncode != 0:
        raise RuntimeError(f"{' '.join(args)}\n{result.stdout[-3000:]}\n{result.stderr[-3000:]}")
    return result.stdout


def podman(*args, **kwargs):
    """podman 명령을 실행하고 표준 출력을 반환합니다."""
    return run(["podman", *args], **kwargs)


def mysql(sql, database=None):
    """MySQL 컨테이너에서 SQL 을 실행하고 표준 출력을 반환합니다."""
    args = ["exec", "-i", MYSQL, "mysql", "-uroot", f"-p{DB_PASSWORD}", "-h127.0.0.1",
            "--default-character-set=utf8mb4", "--batch"]
    if database:
        args.append(database)
    return podman(*args, stdin=sql)


def dump(side):
    """한쪽 DB 전체를 SQL 문자열로 반환합니다."""
    return podman("exec", MYSQL, "mysqldump", "-uroot", f"-p{DB_PASSWORD}", "-h127.0.0.1",
                  "--default-character-set=utf8mb4", "--add-drop-database", "--databases", f"egz_{side}")


def load(side, path):
    """SQL 파일로 한쪽 DB 를 되돌리고 테이블 통계를 갱신합니다."""
    # 복원 직후의 낡은 통계는 실행 계획을 바꿔 정렬 키가 같은 행의 순서가 달라짐
    mysql(path.read_text() + f"\nUSE egz_{side};\nANALYZE TABLE {', '.join(TABLES)};\n")


def artisan(side, *args):
    """한쪽 php 컨테이너에서 artisan 명령을 실행합니다."""
    return podman("exec", "-w", APP_DIR, f"egz-{side}-php", "php", "artisan", *args)


def png(red, green, blue):
    """단색 2x2 PNG 바이트를 반환합니다."""
    def chunk(kind, data):
        return len(data).to_bytes(4, "big") + kind + data + zlib.crc32(kind + data).to_bytes(4, "big")

    header = (2).to_bytes(4, "big") * 2 + bytes([8, 2, 0, 0, 0])
    pixels = (b"\x00" + bytes([red, green, blue]) * 2) * 2
    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", header)
            + chunk(b"IDAT", zlib.compress(pixels)) + chunk(b"IEND", b""))


def today():
    """서울 기준 오늘 날짜를 반환합니다."""
    return dt.datetime.now(SEOUL).date()


def day(offset):
    """오늘에서 offset 일 떨어진 날짜 문자열을 반환합니다."""
    return (today() + dt.timedelta(days=offset)).isoformat()


# ---------------------------------------------------------------------------
# 컨테이너에 넣는 파일
# ---------------------------------------------------------------------------

OLD_DOCKERFILE = """FROM docker.io/library/php:7.2-fpm-alpine
RUN apk add --no-cache tzdata zip libzip-dev && docker-php-ext-install zip pdo_mysql
COPY --from=docker.io/library/composer:2.2 /usr/bin/composer /usr/bin/composer
"""

HOLIDAY_STUB = """
import json, urllib.parse
from http.server import BaseHTTPRequestHandler, HTTPServer

class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        query = urllib.parse.parse_qs(urllib.parse.urlparse(self.path).query)
        year = int(query.get("solYear", ["2026"])[0])
        items = [{"locdate": year * 10000 + d, "dateName": "holiday"} for d in (101, 301, 505, 1225)]
        body = json.dumps({"response": {"body": {"items": {"item": items}}}}).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(body)

HTTPServer(("0.0.0.0", 80), Handler).serve_forever()
"""

# 구글 OAuth 대체: "fake:<메일>" 토큰만 성공
FAKE_GOOGLE = r"""<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Contracts\Factory;

class FakeGoogleProvider extends ServiceProvider
{
    public function boot()
    {
        $this->app->make(Factory::class)->extend('google', function () {
            return new class {
                public function userFromToken($token)
                {
                    if (strpos((string) $token, 'fake:') !== 0) {
                        throw new \Exception('invalid token');
                    }

                    return ['email' => substr($token, 5)];
                }
            };
        });
    }
}
"""

# daily 스케줄 작업을 시각과 무관하게 즉시 실행
RUN_SCHEDULE = r"""<?php
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach ($app->make(Illuminate\Console\Scheduling\Schedule::class)->events() as $event) {
    $event->run($app);
    echo $event->expression, PHP_EOL;
}
"""


def env_file(side):
    """한쪽 서버의 .env 내용을 반환합니다."""
    values = {
        "APP_NAME": "Laravel",
        "APP_ENV": "production",
        "APP_KEY": "base64:" + base64.b64encode(b"egz-compare-key-0123456789abcdef").decode(),
        "APP_DEBUG": "false",
        "APP_URL": "http://localhost",
        "LOG_CHANNEL": "single",
        "DB_CONNECTION": "mysql",
        "DB_HOST": MYSQL,
        "DB_PORT": "3306",
        "DB_DATABASE": f"egz_{side}",
        "DB_USERNAME": "root",
        "DB_PASSWORD": DB_PASSWORD,
        "BROADCAST_DRIVER": "log",
        "CACHE_DRIVER": "file",
        "CACHE_STORE": "file",
        "SESSION_DRIVER": "file",
        "QUEUE_CONNECTION": "sync",
        "MAIL_DRIVER": "smtp",
        "MAIL_MAILER": "smtp",
        "MAIL_HOST": MAIL,
        "MAIL_PORT": "1025",
        "MAIL_ENCRYPTION": "null",
        "MAIL_USERNAME": "admin@example.com",
        "MAIL_PASSWORD": "unused",
        "MAIL_FROM_ADDRESS": "noreply@example.com",
        "MAIL_FROM_NAME": "EGZ",
        "ADMIN_INITIAL_PASSWORD": f'"{ADMIN_INITIAL}"',
        "FOREIGN_INITIAL_PASSWORD": f'"{FOREIGN_INITIAL}"',
        "HOLIDAY_API_KEY": "dummy",
        "MAIN_URL": "http://main.example.com",
        "ADMIN_URL": "http://admin.example.com",
        "RESET_URL": "http://reset.example.com",
    }
    return "".join(f"{key}={value}\n" for key, value in values.items())


# ---------------------------------------------------------------------------
# 환경 구성
# ---------------------------------------------------------------------------

def copy_source(source, target):
    """저장소의 작업 트리를 비밀 파일과 산출물 없이 복사합니다."""
    if target.exists():
        shutil.rmtree(target)
    ignore = shutil.ignore_patterns(".git", ".env", "vendor", "node_modules", "mysql", "mysql_backup",
                                    ".idea", ".claude", "*.key", "*.log", ".DS_Store")
    shutil.copytree(source, target, ignore=ignore, symlinks=True)
    for directory in ["storage/app/public", "storage/framework/cache/data", "storage/framework/sessions",
                      "storage/framework/views", "storage/logs", "bootstrap/cache"]:
        (target / directory).mkdir(parents=True, exist_ok=True)
    for cached in (target / "bootstrap/cache").glob("*.php"):
        cached.unlink()


def inject_fakes(work):
    """복사본에만 가짜 구글 로그인과 스케줄 실행 스크립트를 넣습니다."""
    for side in PORTS:
        app = work / side
        (app / "app/Providers/FakeGoogleProvider.php").write_text(FAKE_GOOGLE)
        (app / "run_schedule.php").write_text(RUN_SCHEDULE)
        (app / ".env").write_text(env_file(side))

    providers = work / "new/bootstrap/providers.php"
    providers.write_text(providers.read_text().replace(
        "];", "    App\\Providers\\FakeGoogleProvider::class,\n];"))

    config = work / "old/config/app.php"
    marker = "App\\Providers\\AppServiceProvider::class,"
    content = config.read_text()
    if marker not in content:
        raise RuntimeError("구 config/app.php 에서 provider 등록 위치를 찾지 못함")
    config.write_text(content.replace(marker, marker + "\n        App\\Providers\\FakeGoogleProvider::class,"))


def wait_until(check, what, timeout=300):
    """check 가 예외 없이 끝날 때까지 대기합니다.

    Raises:
        RuntimeError: 제한 시간을 넘겼을 때 발생합니다.
    """
    deadline = time.time() + timeout
    while True:
        try:
            return check()
        except Exception as error:
            if time.time() > deadline:
                raise RuntimeError(f"{what} 대기 시간 초과: {error}") from error
            time.sleep(2)


def down():
    """비교용 컨테이너와 네트워크를 제거합니다."""
    for name in CONTAINERS:
        podman("rm", "-f", "-v", name, check=False)
    podman("network", "rm", NETWORK, check=False)


def up(args):
    """컨테이너를 띄우고 DB 를 만든 뒤 초기 상태를 저장합니다."""
    work = args.workdir
    work.mkdir(parents=True, exist_ok=True)
    down()

    log("저장소 복사")
    copy_source(args.old, work / "old")
    copy_source(args.new, work / "new")
    inject_fakes(work)
    (work / "stub.py").write_text(HOLIDAY_STUB)
    (work / "old-image").mkdir(exist_ok=True)
    (work / "old-image/Dockerfile").write_text(OLD_DOCKERFILE)

    log("이미지 빌드")
    podman("build", "-t", "egz-old-php", str(work / "old-image"))
    podman("build", "-t", "egz-new-php", str(work / "new"))

    log("mysql / mailpit / 공휴일 stub 시작")
    podman("network", "create", NETWORK)
    podman("run", "-d", "--name", MYSQL, "--network", NETWORK, "--platform", "linux/amd64",
           "-e", f"MYSQL_ROOT_PASSWORD={DB_PASSWORD}", "-e", "TZ=Asia/Seoul",
           "docker.io/library/mysql:5.7.26",
           "--character-set-server=utf8mb4", "--collation-server=utf8mb4_unicode_ci")
    podman("run", "-d", "--name", MAIL, "--network", NETWORK, "-p", f"127.0.0.1:{MAIL_PORT}:8025",
           "-e", "MP_SMTP_AUTH_ACCEPT_ANY=1", "-e", "MP_SMTP_AUTH_ALLOW_INSECURE=1",
           "docker.io/axllent/mailpit:latest")
    podman("run", "-d", "--name", STUB, "--network", NETWORK, "-v", f"{work / 'stub.py'}:/stub.py:ro",
           "docker.io/library/python:3-alpine", "python", "/stub.py")
    stub_ip = podman("inspect", "-f", f'{{{{(index .NetworkSettings.Networks "{NETWORK}").IPAddress}}}}',
                     STUB).strip()

    cache = work / "composer-cache"
    cache.mkdir(exist_ok=True)
    fpm = ("printf '[www]\\nuser=root\\ngroup=root\\nclear_env=no\\n' > /usr/local/etc/php-fpm.d/zz-root.conf"
           " && exec php-fpm -R")
    for side, port in PORTS.items():
        log(f"{side}: composer install")
        podman("run", "--rm", "-v", f"{work / side}:{APP_DIR}", "-v", f"{cache}:/composer-cache",
               "-e", "COMPOSER_CACHE_DIR=/composer-cache", "-e", "COMPOSER_ALLOW_SUPERUSER=1",
               "-w", APP_DIR, f"egz-{side}-php",
               "composer", "install", "--no-dev", "--no-interaction", "--prefer-dist")
        podman("run", "-d", "--name", f"egz-{side}-php", "--network", NETWORK, "-e", "TZ=Asia/Seoul",
               "--add-host", f"apis.data.go.kr:{stub_ip}", "-v", f"{work / side}:{APP_DIR}",
               f"egz-{side}-php", "sh", "-c", fpm)

        conf = (args.new / "docker/nginx/default.conf").read_text().replace("php:9000", f"egz-{side}-php:9000")
        (work / f"nginx-{side}.conf").write_text(conf)
        podman("run", "-d", "--name", f"egz-{side}-web", "--network", NETWORK, "-p", f"127.0.0.1:{port}:80",
               "-v", f"{work / side}:{APP_DIR}",
               "-v", f"{work / f'nginx-{side}.conf'}:/etc/nginx/conf.d/default.conf:ro",
               "docker.io/library/nginx:stable-alpine")

    log("DB 초기화")
    wait_until(lambda: mysql("SELECT 1"), "mysql")
    mysql("CREATE DATABASE egz_old; CREATE DATABASE egz_new;")

    log("old: migrate, passport:install, 시드")
    artisan("old", "migrate", "--force")
    artisan("old", "passport:install")
    mysql(seed_sql(), "egz_old")

    log("new: 구 DB 를 복제해 배포 절차(migrate → keys → clients) 수행")
    mysql(dump("old").replace("`egz_old`", "`egz_new`"))
    artisan("new", "migrate", "--force")
    artisan("new", "passport:keys", "--force")
    for provider in ["admins", "foreigners"]:
        artisan("new", "passport:client", "--personal", f"--name={provider}",
                f"--provider={provider}", "--no-interaction")

    for side in PORTS:
        artisan(side, "storage:link")
        seed_files(work / side)
        for key in (work / side / "storage").glob("*.key"):
            key.chmod(0o600)
        (work / f"base-{side}.sql").write_text(dump(side))
        snapshot_files(work, side, f"base-files-{side}")

    (work / "state.json").write_text(json.dumps({"seeded": today().isoformat()}))
    log(f"구성 완료: old http://127.0.0.1:{PORTS['old']}  new http://127.0.0.1:{PORTS['new']}")


# ---------------------------------------------------------------------------
# 합성 데이터
# ---------------------------------------------------------------------------

SECT_NOW, SECT_NEXT, SECT_PAST = "2026 겨울학기", "2027 봄학기", "2025 지난학기"
RESULT_SCHEDULES = [3, 4]


def bcrypt(password):
    """구 컨테이너의 PHP 로 bcrypt 해시를 만듭니다."""
    return podman("exec", "egz-old-php", "php", "-r",
                  "echo password_hash($argv[1], PASSWORD_BCRYPT, ['cost' => 4]);", "--", password)


def insert(table, columns, rows):
    """INSERT 문을 반환합니다."""
    def quote(value):
        if value is None:
            return "NULL"
        return "'" + str(value).replace("\\", "\\\\").replace("'", "''") + "'"

    values = ",".join("(" + ",".join(quote(v) for v in row) + ")" for row in rows)
    return f"INSERT INTO {table} ({columns}) VALUES {values};\n"


def seed_sql():
    """시나리오가 전제하는 합성 데이터의 SQL 을 반환합니다."""
    admin_pw, admin_init = bcrypt(PASSWORD), bcrypt(ADMIN_INITIAL)
    for_pw, for_init = bcrypt(PASSWORD), bcrypt(FOREIGN_INITIAL)
    stamp = (SEED_TIME, SEED_TIME)
    sql = "SET FOREIGN_KEY_CHECKS=0;\n"
    sql += insert("admins", "id,account,password,name,created_at,updated_at",
                  [(1, "oic_yju", admin_pw, "국제교류원", *stamp), (2, "init_admin", admin_init, "초기관리자", *stamp)])
    sql += insert("departments", "dept_id,dept_name,created_at,updated_at",
                  [(1, "컴퓨터정보계열", *stamp), (2, "기계계열", *stamp), (3, "삭제용학과", *stamp)])
    sql += insert("settings",
                  "setting_date,max_res_per_day,max_std_once,res_start_period,res_end_period,once_meet_time,"
                  "once_rest_time,min_absent,max_absent,once_limit_period,result_input_deadline",
                  [(SEED_TIME, 2, 4, 7, 1, 20, 10, 3, 5, 3, 3)])
    sql += insert("sections", "sect_id,sect_name,sect_start_date,sect_end_date", [
        (1, SECT_NOW, f"{day(-40)} 00:00:00", f"{day(40)} 00:00:00"),
        (2, SECT_NEXT, f"{day(60)} 00:00:00", f"{day(90)} 00:00:00"),
        (3, SECT_PAST, f"{day(-400)} 00:00:00", f"{day(-300)} 00:00:00"),
    ])

    foreigners = [(2000001, for_pw, 1, "John", "영어", "미국", 0, 0, 1),
                  (2000002, for_pw, 2, "Yuki", "일본어", "일본", 1, 2, 0),
                  (2000003, for_pw, 1, "Wang", "중국어", "중국", 0, 0, 0),
                  (2000004, for_init, 2, "Newbie", "영어", "영국", 0, 0, 0)]
    sql += insert("student_foreigners",
                  "std_for_id,password,std_for_dept,std_for_name,std_for_lang,std_for_country,"
                  "std_for_num_of_delay_permission,std_for_num_of_delay_input,std_for_state_of_favorite,"
                  "created_at,updated_at", [(*row, *stamp) for row in foreigners])
    sql += insert("student_foreigners_contacts",
                  "std_for_id,std_for_phone,std_for_mail,std_for_zoom_id,created_at,updated_at",
                  [(sid, f"010-2000-000{i}", f"kakao{i}", 1000000000 + i, *stamp)
                   for i, sid in enumerate([2000001, 2000002, 2000003, 2000004], 1)])

    koreans = []
    for i in range(1, 15):
        permitted = 0 if i == 3 else 1
        restricted = 1 if i == 4 else 0
        absent = {4: 3, 5: 2}.get(i, 0)
        mail = "outsider@gmail.com" if i == 6 else f"k{i}@g.yju.ac.kr"
        koreans.append((1000000 + i, 1 + i % 2, f"학생{i:02d}", f"010-1000-{i:04d}", mail,
                        i, absent, permitted, restricted, *stamp))
    sql += insert("student_koreans",
                  "std_kor_id,std_kor_dept,std_kor_name,std_kor_phone,std_kor_mail,std_kor_num_of_attendance,"
                  "std_kor_num_of_absent,std_kor_state_of_permission,std_kor_state_of_restriction,"
                  "created_at,updated_at", koreans)
    sql += insert("restricted_student_koreans",
                  "restrict_id,restrict_std_kor,restrict_reason,restrict_start_date,restrict_end_date,"
                  "created_at,updated_at",
                  [(1, 1000004, "결석", f"{day(-1)} 09:00:00", f"{day(5)} 00:00:00", *stamp)])
    sql += insert("work_student_foreigners", "work_list_id,work_std_for,work_sect",
                  [(1, 2000001, 1), (2, 2000002, 1), (3, 2000003, 1), (4, 2000001, 2), (5, 2000002, 3)])

    # (id, 학기, 유학생, 날짜 오프셋, 시, 결과입력, 승인, 유형, 장소)
    schedules = [
        (1, 1, 2000001, -2, 10, 0, 0, "online", None),
        (2, 1, 2000001, -2, 11, 0, 0, "online", None),
        (3, 1, 2000002, -1, 10, 1, 0, "online", None),
        (4, 1, 2000002, -3, 10, 1, 1, "online", None),
        (5, 1, 2000001, 2, 10, 0, 0, "online", None),
        (6, 1, 2000001, 2, 11, 0, 0, "online", None),
        (7, 1, 2000002, 3, 10, 0, 0, "offline", "본관 101"),
        (8, 1, 2000001, 0, 10, 0, 0, "online", None),
        (9, 1, 2000001, -1, 11, 0, 0, "online", None),
        (10, 1, 2000003, 4, 10, 0, 0, "online", None),
        (11, 3, 2000002, -350, 10, 1, 1, "online", None),
    ]
    sql += insert("schedules",
                  "sch_id,sch_sect,sch_std_for,sch_start_date,sch_end_date,sch_state_of_result_input,"
                  "sch_state_of_permission,sch_for_zoom_pw,sch_for_zoom_link,sch_type,sch_location",
                  [(sid, sect, std, f"{day(off)} {hour}:00:00", f"{day(off)} {hour}:20:00", result, perm,
                    SEED_ZOOM_PW, "https://zoom.example.com/j/1", kind, place)
                   for sid, sect, std, off, hour, result, perm, kind, place in schedules])

    # (id, 스케줄, 한국인, 승인, 출석)
    reservations = [(1, 1, 1000001, 1, 0), (2, 3, 1000001, 1, 0), (3, 3, 1000002, 1, 0), (4, 3, 1000005, 1, 0),
                    (5, 4, 1000001, 1, 1), (6, 4, 1000002, 1, 1), (7, 5, 1000002, 0, 0), (8, 7, 1000001, 1, 0),
                    (9, 8, 1000001, 0, 0), (10, 9, 1000002, 1, 0), (11, 11, 1000001, 1, 1)]
    sql += insert("reservations",
                  "res_id,res_sch,res_std_kor,res_state_of_permission,res_state_of_attendance,created_at,updated_at",
                  [(*row, *stamp) for row in reservations])
    sql += insert("schedules_result_imgs", "sch_id,start_img_url,end_img_url,created_at,updated_at",
                  [(sid, f"{SECT_NOW}/{sid}_S.png", f"{SECT_NOW}/{sid}_E.png", *stamp) for sid in RESULT_SCHEDULES])
    sql += insert("notices", "noti_id,noti_url,noti_title,noti_content,noti_views,created_at,updated_at", [
        (1, "zone", "공지1", "내용1", 0, "2026-01-01 09:00:00", SEED_TIME),
        (2, "zone", "공지2", "내용2", 5, "2026-01-02 09:00:00", SEED_TIME),
        (3, "center", "센터공지", "내용3", 0, "2026-01-03 09:00:00", SEED_TIME),
    ])
    sql += insert("notices_imgs", "id,noti_id,noti_img_url,created_at,updated_at",
                  [(1, 1, "notice/1-0.png", *stamp)])
    return sql + "SET FOREIGN_KEY_CHECKS=1;\n"


def seed_files(app):
    """시드 데이터가 가리키는 이미지 파일을 만듭니다."""
    public = app / "storage/app/public"
    for sid in RESULT_SCHEDULES:
        for suffix, color in [("S", (255, 0, 0)), ("E", (0, 0, 255))]:
            path = public / SECT_NOW / f"{sid}_{suffix}.png"
            path.parent.mkdir(exist_ok=True)
            path.write_bytes(png(*color))
    (public / "notice").mkdir(exist_ok=True)
    (public / "notice/1-0.png").write_bytes(png(0, 255, 0))


def snapshot_files(work, side, name):
    """업로드 디렉터리를 name 으로 저장합니다."""
    target = work / side / "snapshots" / name
    if target.exists():
        shutil.rmtree(target)
    shutil.copytree(work / side / "storage/app/public", target)


def restore_files(side, name):
    """업로드 디렉터리를 저장한 상태로 되돌립니다."""
    # 호스트에서 바꾸면 컨테이너의 파일 캐시가 어긋나므로 컨테이너 안에서 복원
    podman("exec", "-w", APP_DIR, f"egz-{side}-php", "sh", "-c",
           'find storage/app/public -mindepth 1 -delete && cp -a "snapshots/$1/." storage/app/public/', "sh", name)


def file_state(work, side):
    """업로드 파일의 {상대경로: 해시} 를 반환합니다."""
    def digest(path):
        content = path.read_bytes()
        # zip 은 생성 시각이 섞이므로 항목 이름과 CRC 만 비교
        if path.suffix == ".zip":
            with zipfile.ZipFile(path) as archive:
                content = repr(sorted((i.filename, i.CRC) for i in archive.infolist())).encode()
        return hashlib.sha1(content).hexdigest()[:12]

    public = work / side / "storage/app/public"
    return {str(path.relative_to(public)): digest(path)
            for path in sorted(public.rglob("*")) if path.is_file()}


# ---------------------------------------------------------------------------
# 요청 시나리오
# ---------------------------------------------------------------------------

def step(method, path, auth="admin", data=None, files=None, headers=None, form=False):
    """요청 하나를 정의합니다."""
    return {"method": method, "path": path, "auth": auth, "data": data or {}, "files": files,
            "headers": headers or {}, "form": form}


def scenarios():
    """(이름, [요청...]) 목록을 반환합니다. 첫 요청은 라우트의 정상 호출입니다."""
    cases = []

    def add(name, *steps):
        cases.append((name, list(steps)))

    def admin(method, path, **data):
        return step(method, f"/admin{path}", "admin", data)

    def kor(method, path, who="k1", **data):
        return step(method, f"/korean{path}", f"kor:{who}@g.yju.ac.kr", data)

    def foreigner(method, path, who="for", **data):
        return step(method, f"/foreigner{path}", who, data)

    image = lambda name, color: (name, f"{name}.png", "image/png", png(*color))

    # 로그인 / 로그아웃
    login_admin = {"account": "oic_yju", "password": PASSWORD, "provider": "admins"}
    login_for = {"std_for_id": "2000001", "password": PASSWORD, "provider": "foreigners"}
    add("login-admin", step("POST", "/login/admin", None, login_admin))
    add("login-admin-wrong", step("POST", "/login/admin", None, {**login_admin, "password": "Wrong!pass9"}))
    add("login-admin-initial", step("POST", "/login/admin", None,
                                    {**login_admin, "account": "init_admin", "password": ADMIN_INITIAL}))
    add("login-foreigner", step("POST", "/login/foreigner", None, login_for))
    for lang in ["eng", "jp"]:
        add(f"login-foreigner-{lang}", step("POST", "/login/foreigner", None, login_for,
                                            headers={"Accept-Language": lang}))
        add(f"login-foreigner-wrong-{lang}", step("POST", "/login/foreigner", None,
                                                  {**login_for, "password": "Wrong!pass9"},
                                                  headers={"Accept-Language": lang}))
    add("login-foreigner-initial", step("POST", "/login/foreigner", None,
                                        {**login_for, "std_for_id": "2000004", "password": FOREIGN_INITIAL}))
    for who in ["k1", "k3", "k4", "nobody"]:
        add(f"login-korean-{who}", step("POST", "/login/korean", f"kor:{who}@g.yju.ac.kr"))
    add("login-korean-outsider", step("POST", "/login/korean", "kor:outsider@gmail.com"))
    add("login-korean-badtoken", step("POST", "/login/korean", "bad-token"))
    add("logout-admin", step("POST", "/logout", "admin"), admin("GET", "/setting"))
    add("logout-foreigner", step("POST", "/logout", "for"), foreigner("GET", "/schedule",
                                                                      start_date=day(0), end_date=day(7)))

    # 관리자: 공휴일, 유학생
    add("holiday", admin("GET", "/holiday", year=2027))
    add("holiday-default", admin("GET", "/holiday"))
    for column, value in [("std_for_id", 2000001), ("std_for_name", "Yuki"), ("std_for_phone", "010-2000-0001"),
                          ("std_for_mail", "kakao2"), ("std_for_name", "nobody")]:
        add(f"foreigner-search-{column}-{value}",
            admin("POST", "/foreigner/search", column=column, column_data=value))
    add("foreigner-show", admin("GET", "/foreigner", foreigners=[2000001, 2000002]))
    add("foreigner-show-none", admin("GET", "/foreigner", foreigners=[9999999]))
    add("foreigner-nowork", admin("GET", "/foreigner/no_work/1"))
    add("foreigner-work", admin("GET", "/foreigner/work/1"))
    add("foreigner-work-empty", admin("GET", "/foreigner/work/2"))
    add("foreigner-work-special", admin("GET", "/foreigner/work/special/1", sch_start_date=day(0)))
    add("foreigner-work-store", admin("POST", "/foreigner/work/1", foreigners=[2000004, 9999999]))
    add("foreigner-work-duplicate", admin("POST", "/foreigner/work/1", foreigners=[2000004, 2000001]))
    add("foreigner-work-destroy", admin("DELETE", "/foreigner/work/3"))
    account = {"std_for_id": 2000009, "std_for_dept": 1, "std_for_name": "Added", "std_for_lang": "영어",
               "std_for_country": "캐나다", "std_for_phone": "010-2000-0009", "std_for_mail": "kakao9",
               "std_for_zoom_id": 1000000009}
    add("foreigner-create", admin("POST", "/foreigner/account", **account),
        step("POST", "/login/foreigner", None,
             {"std_for_id": "2000009", "password": FOREIGN_INITIAL, "provider": "foreigners"}))
    add("foreigner-create-duplicate", admin("POST", "/foreigner/account", **{**account, "std_for_id": 2000001}))
    add("foreigner-create-baddept", admin("POST", "/foreigner/account", **{**account, "std_for_dept": 999}))
    add("foreigner-update", admin("PATCH", "/foreigner/account/update/2000003",
                                  **{**account, "std_for_id": 2000003}))
    add("foreigner-password-reset", admin("PATCH", "/foreigner/account/2000001"),
        step("POST", "/login/foreigner", None, {**login_for, "password": FOREIGN_INITIAL}))
    add("foreigner-destroy", admin("DELETE", "/foreigner/account/2000003"))
    add("foreigner-destroy-scheduled", admin("DELETE", "/foreigner/account/2000001"))
    add("foreigner-favorite", admin("GET", "/foreigner/account/2000002", favorite_bool=1))

    # 관리자: 한국인
    for order in ["std_kor_dept", "std_kor_state_of_restriction", "std_kor_num_of_attendance",
                  "std_kor_num_of_absent"]:
        add(f"korean-index-{order}", admin("GET", "/korean", orderby=order))
    add("korean-index-page2", admin("GET", "/korean", orderby="std_kor_num_of_attendance", page=2))
    for column, value in [("std_kor_id", 1000004), ("std_kor_name", "학생01"), ("std_kor_phone", "010-1000-0002"),
                          ("std_kor_mail", "k5@g.yju.ac.kr"), ("std_kor_name", "nobody")]:
        add(f"korean-search-{column}-{value}", admin("POST", "/korean", column=column, column_data=value))
    add("korean-approval-index", admin("GET", "/korean/account"))
    add("korean-approve", admin("PATCH", "/korean/account", approval=[1000003]), admin("GET", "/korean/account"))
    add("korean-destroy", admin("DELETE", "/korean/account/1000003"))
    add("korean-destroy-reserved", admin("DELETE", "/korean/account/1000001"))
    add("restrict-index", admin("GET", "/korean/restrict", std_kor_id=1000004))
    add("restrict-index-none", admin("GET", "/korean/restrict", std_kor_id=1000001))
    add("restrict-register", admin("POST", "/korean/restrict", std_kor_id=1000001, restrict_reason="사유",
                                   restrict_period=3))
    add("restrict-register-semester", admin("POST", "/korean/restrict", std_kor_id=1000002,
                                            restrict_reason="사유", restrict_period=999))
    add("restrict-register-duplicate", admin("POST", "/korean/restrict", std_kor_id=1000004,
                                             restrict_reason="사유", restrict_period=3))
    add("restrict-register-unknown", admin("POST", "/korean/restrict", std_kor_id=9999999,
                                           restrict_reason="사유", restrict_period=3))
    add("restrict-release", admin("PATCH", "/korean/restrict/1"), admin("PATCH", "/korean/restrict/1"))

    # 관리자: 학기
    add("section-index-year", admin("GET", "/section", year=today().year))
    add("section-index-name", admin("GET", "/section", name=SECT_NOW))
    add("section-index-id", admin("GET", "/section", sect_id=1))
    add("section-store", admin("POST", "/section", sect_name="새 학기", sect_start_date=day(100),
                               sect_end_date=day(130)))
    add("section-store-duplicate", admin("POST", "/section", sect_name=SECT_NOW, sect_start_date=day(100),
                                         sect_end_date=day(130)))
    add("section-update", admin("PATCH", "/section/2", sect_start_date=day(61), sect_end_date=day(95)))
    add("section-update-shrink", admin("PATCH", "/section/1", sect_start_date=day(-40), sect_end_date=day(1)))
    add("section-update-started", admin("PATCH", "/section/1", sect_start_date=day(-10), sect_end_date=day(40)))
    add("section-destroy", admin("DELETE", "/section/2"))
    add("section-destroy-started", admin("DELETE", "/section/1"))
    add("section-lastday", admin("GET", "/section/lastday/1"))
    add("section-lastday-empty", admin("GET", "/section/lastday/2"))

    # 관리자: 스케줄
    add("schedule-show", admin("GET", "/schedule", search_date=day(2)))
    add("schedule-show-offline", admin("GET", "/schedule", search_date=day(3), is_offline=1))
    plan = {"sect_id": 2, "std_for_id": 2000001, "exception_mode": False,
            "schedule": {"월": [10, 11], "화": [13], "수": [], "목": [14], "금": [15]},
            "ecept_date": [day(63)]}
    add("schedule-store", admin("POST", "/schedule", **plan))
    add("schedule-store-offline", admin("POST", "/schedule", **plan, sch_type="offline", sch_location="본관"))
    add("schedule-store-started", admin("POST", "/schedule", **{**plan, "sect_id": 1}))
    add("schedule-store-exception", admin("POST", "/schedule", **{**plan, "sect_id": 1, "exception_mode": True},
                                          sch_start_date=day(10), sch_end_date=day(20)))
    add("schedule-store-exception-overlap",
        admin("POST", "/schedule", **{**plan, "sect_id": 1, "exception_mode": True},
              sch_start_date=day(1), sch_end_date=day(20)))
    add("schedule-destroy-all", admin("DELETE", "/schedule", sect_id=1, std_for_id=2000001))
    add("schedule-destroy-all-none", admin("DELETE", "/schedule", sect_id=2, std_for_id=2000001))
    add("schedule-destroy-date", admin("DELETE", "/schedule/date", date=day(2)))
    add("schedule-destroy-date-none", admin("DELETE", "/schedule/date", date=day(200)))
    add("schedule-destroy-from", admin("DELETE", "/schedule/special/1", sch_start_date=day(0), std_for_id=2000001))
    add("schedule-destroy-from-outside",
        admin("DELETE", "/schedule/special/1", sch_start_date=day(100), std_for_id=2000001))
    add("schedule-store-some", admin("POST", "/schedule/some", sect_id=1, schedule=[
        {"std_for_id": 2000003, "date": day(5), "times": [10, 11]},
        {"std_for_id": 2000001, "date": day(2), "times": [10]}]))
    update = {"sch_std_for": 2000001, "sch_start_date": f"{day(6)} 09:00:00", "sch_end_date": f"{day(6)} 09:20:00"}
    add("schedule-update", admin("PATCH", "/schedule/some/6", **update))
    add("schedule-update-offline", admin("PATCH", "/schedule/some/6", **update, sch_type="offline",
                                         sch_location="별관"))
    add("schedule-online-offline", admin("PATCH", "/schedule/update_online_offline_location/7",
                                         sch_type="online"))
    add("schedule-destroy", admin("DELETE", "/schedule/some/10"))
    add("reservation-add-by-admin", admin("POST", "/schedule/add/6", std_kor_id=1000007))
    add("reservation-add-by-admin-duplicate", admin("POST", "/schedule/add/5", std_kor_id=1000002))
    add("reservation-add-by-admin-unknown", admin("POST", "/schedule/add/6", std_kor_id=9999999))
    add("reservation-destroy-by-admin", admin("DELETE", "/schedule/add/7"))
    add("uninputed", admin("GET", f"/schedule/uninputed/{day(-2)}"))
    add("unapproved-0", admin("GET", f"/schedule/unapproved/{day(-1)}", sch_state_of_permission=0))
    add("unapproved-1", admin("GET", f"/schedule/unapproved/{day(-3)}", sch_state_of_permission=1))
    add("result-image", admin("GET", "/schedule/image/3"))
    add("result-image-none", admin("GET", "/schedule/image/1"))
    add("approval", admin("PATCH", "/schedule/approval/3", attendance=[1000001, 1000002], absent=[1000005]),
        admin("GET", "/korean/restrict", std_kor_id=1000005))
    add("approval-duplicate", admin("PATCH", "/schedule/approval/4", attendance=[1000001]))
    add("attendance-toggle", admin("PATCH", "/schedule/update/4", std_kor_id=1000001))
    add("attendance-toggle-unknown", admin("PATCH", "/schedule/update/4", std_kor_id=9999999))
    add("schedule-location", admin("PATCH", "/schedule/location/7", sch_location="새 장소"))

    # 관리자: 학과, 설정, 내보내기, 예약, 공지
    add("department-store", admin("POST", "/department", dept_name="신규학과"))
    add("department-store-duplicate", admin("POST", "/department", dept_name="기계계열"))
    add("department-update", admin("PATCH", "/department/3", dept_name="변경학과"))
    add("department-destroy", admin("DELETE", "/department/3"))
    add("department-destroy-used", admin("DELETE", "/department/1"))
    add("setting-index", admin("GET", "/setting"))
    setting = {"max_res_per_day": 3, "max_std_once": 5, "res_start_period": 6, "res_end_period": 2,
               "once_meet_time": 25, "once_rest_time": 15, "min_absent": 2, "max_absent": 6,
               "once_limit_period": 4, "result_input_deadline": 2}
    add("setting-store", admin("POST", "/setting", **setting), admin("GET", "/setting"))
    add("setting-store-invalid", admin("POST", "/setting", **{**setting, "res_start_period": 1}))
    add("setting-reset", admin("GET", "/setting/reset", factory_reset=0))
    add("setting-reset-factory", admin("GET", "/setting/reset", factory_reset=1))
    add("export-department", admin("GET", "/export/department"))
    add("export-korean", admin("GET", "/export/korean"))
    add("export-foreigner", admin("GET", "/export/foreigner"))
    add("export-foreigner-section", admin("GET", "/export/foreigner/sect/1"))
    add("export-schedule", admin("GET", "/export/schedule", start_date=day(-5), end_date=day(5)))
    add("export-schedule-offline", admin("GET", "/export/schedule", start_date=day(-5), end_date=day(5),
                                         is_offline=1))
    add("export-reservation", admin("GET", "/export/reservation", start_date=day(-5), end_date=day(5)))
    add("export-result-zip", admin("GET", "/export/result/1"))
    add("export-result-zip-empty", admin("GET", "/export/result/2"))
    add("admin-reservation-show", admin("GET", "/reservation/3"))
    add("admin-reservation-show-none", admin("GET", "/reservation/6"))
    add("admin-reservation-permission", admin("PATCH", "/reservation/permission/3",
                                              permission_std_kor_id_list=[1000001],
                                              not_permission_std_kor_id_list=[1000002]))
    notice = {"noti_url": "zone", "noti_title": "새 공지", "noti_content": "본문"}
    add("notice-store", step("POST", "/admin/notice", "admin", notice,
                             files=[image("noti_imgs[0]", (1, 2, 3))], form=True))
    add("notice-store-noimage", admin("POST", "/notice", **notice))
    add("notice-destroy", admin("DELETE", "/notice/1"))

    # 유학생
    add("foreigner-schedule", foreigner("GET", "/schedule", start_date=day(-5), end_date=day(5)))
    add("foreigner-schedule-offline", foreigner("GET", "/schedule", who="for2", start_date=day(-5),
                                                end_date=day(5), is_offline=1))
    add("foreigner-password", foreigner("PATCH", "/password", password="Changed!pw1"),
        step("POST", "/login/foreigner", None, {**login_for, "password": "Changed!pw1"}))
    add("foreigner-password-weak", foreigner("PATCH", "/password", password="weak"))
    add("foreigner-reservation-show", foreigner("GET", "/reservation/5"))
    add("foreigner-reservation-show-none", foreigner("GET", "/reservation/6"))
    add("foreigner-reservation-show-jp", step("GET", "/foreigner/reservation/6", "for",
                                              headers={"Accept-Language": "jp"}))
    add("foreigner-reservation-others", foreigner("GET", "/reservation/3"))
    add("foreigner-permission", foreigner("PATCH", "/reservation/permission/5",
                                          permission_std_kor_id_list=[1000002]))
    result = {"attendance_std_kor_id_list": [1000002], "absent_std_kor_id_list": []}
    images = [image("result_start_img", (10, 20, 30)), image("result_end_img", (30, 20, 10))]
    upload = step("POST", "/foreigner/reservation/result/9", "for", result, files=images, form=True)
    add("foreigner-result", upload, upload)
    add("foreigner-result-noimage", foreigner("POST", "/reservation/result/9", **result))

    # 한국인
    add("korean-schedule", kor("GET", "/schedule"))
    add("korean-schedule-offline", kor("GET", "/schedule", is_offline=1))
    add("korean-schedule-show", kor("GET", "/schedule/5"))
    add("korean-section", kor("GET", "/section"))
    add("korean-section-none", kor("GET", "/section", who="k7"))
    add("korean-rank", kor("GET", "/section/rank/1"))
    add("korean-rank-none", kor("GET", "/section/rank/1", who="k7"))
    add("korean-setting", kor("GET", "/setting"))
    add("korean-reservation", kor("GET", "/reservation"))
    add("korean-reservation-none", kor("GET", "/reservation", who="k7"))
    add("korean-reserve", kor("POST", "/reservation/6", who="k7"), kor("POST", "/reservation/6", who="k7"))
    add("korean-reserve-same-time", kor("POST", "/reservation/5"))
    add("korean-reserve-past", kor("POST", "/reservation/1", who="k7"))
    add("korean-reserve-full", *[kor("POST", "/reservation/6", who=f"k{i}") for i in [7, 8, 9, 10, 11]])
    add("korean-cancel", kor("DELETE", "/reservation/8"))
    add("korean-cancel-others", kor("DELETE", "/reservation/7"))
    add("korean-cancel-past", kor("DELETE", "/reservation/1"))
    add("korean-result", kor("GET", "/reservation/result", sect_id=1,
                             search_month=(today() - dt.timedelta(days=3)).month))
    add("korean-unapproved", kor("GET", "/schedule", who="k3"))
    add("korean-outsider", kor("GET", "/schedule").copy() | {"auth": "kor:outsider@gmail.com"})

    # 공용
    register = {"std_kor_id": 1000099, "std_kor_dept": 1, "std_kor_name": "신입생", "std_kor_phone": "010-1000-0099"}
    add("korean-register", step("POST", "/korean/account", "kor:new@g.yju.ac.kr", register))
    add("korean-register-outsider", step("POST", "/korean/account", "kor:new@naver.com", register))
    add("korean-register-duplicate", step("POST", "/korean/account", "kor:k1@g.yju.ac.kr", register))
    add("korean-register-badtoken", step("POST", "/korean/account", "bad-token", register))
    add("department-index", step("GET", "/department", None))
    add("notice-index", step("GET", "/notice", None, {"noti_url": "zone", "num_of_notice": 10}))
    add("notice-index-center", step("GET", "/notice", None, {"noti_url": "center", "num_of_notice": 1}))
    add("notice-images", step("GET", "/notice/1", None))
    add("zoom-link", step("POST", "/schedule/update/5/zoom-link", None,
                          {"sch_for_zoom_link": "https://zoom.example.com/j/2"}))
    add("reset-request", step("POST", "/reset", None), step("GET", "/reset", None),
        step("POST", "/login/admin", None, {**login_admin, "password": ADMIN_INITIAL}))
    add("reset-run-expired", step("GET", "/reset", None))
    add("password-update-empty", step("POST", "/password/update", None, form=True))
    add("password-update-without-token", step("POST", "/password/update", None, {
        "provider": "admins", "account": "oic_yju", "password": "Changed!pw1",
        "password_confirmation": "Changed!pw1"}, form=True),
        step("POST", "/login/admin", None, {**login_admin, "password": "Changed!pw1"}))
    for provider, account_field, account_id, initial in [
            ("admins", "account", "init_admin", ADMIN_INITIAL),
            ("foreigners", "std_for_id", "2000004", FOREIGN_INITIAL)]:
        path = "/login/admin" if provider == "admins" else "/login/foreigner"
        login = {account_field: account_id, "provider": provider}
        submit = step("POST", "/password/update", None, {"password": "Changed!pw1",
                                                         "password_confirmation": "Changed!pw1"}, form=True)
        submit["from_form"] = True
        add(f"password-update-flow-{provider}",
            step("POST", path, None, {**login, "password": initial}), submit,
            step("POST", path, None, {**login, "password": "Changed!pw1"}))

    # 라우팅 공통 동작
    add("options", step("OPTIONS", "/department", None, headers={"Origin": "http://example.com",
                                                               "Access-Control-Request-Method": "GET"}))
    add("cors-get", step("GET", "/department", None, headers={"Origin": "http://example.com"}))
    add("method-not-allowed", step("PUT", "/department", None))
    add("not-found", step("GET", "/nope", None))
    add("oauth-token", step("POST", "/../oauth/token", None, {"grant_type": "password"}))
    add("storage-file", step("GET", "/../storage/notice/1-0.png", None))
    return cases


def variants(cases):
    """정상 호출에서 미인증, 타 권한, 빈 입력, 없는 ID, Accept 없음 변형을 만듭니다."""
    seen, result = set(), []
    for name, steps in cases:
        first = steps[0]
        route = (first["method"], re.sub(r"/(\d+|\d{4}-\d\d-\d\d)(?=/|$)", "/{id}", first["path"]))
        if route in seen or first["path"].startswith("/..") or name in ("options", "cors-get", "not-found"):
            continue
        seen.add(route)
        auth = first["auth"]

        def add(suffix, **changes):
            result.append((f"{name}~{suffix}", [{**first, **changes}]))

        add("empty", data={}, files=None)
        add("empty-noaccept", data={}, files=None, headers={"Accept": ""})
        if auth is not None:
            add("noauth", auth=None)
            add("badtoken", auth="bad-token")
        if auth == "admin":
            add("as-foreigner", auth="for")
            add("guard-foreigner", auth="for", data={**first["data"], "guard": "foreigner"})
        if auth in ("for", "for2"):
            add("as-admin", auth="admin")
            add("guard-admin", auth="admin", data={**first["data"], "guard": "admin"})
        if "/{id}" in route[1]:
            add("missing-id", path=re.sub(r"/\d+(?=/|$)", "/999999", first["path"]))
    return result


# ---------------------------------------------------------------------------
# 요청 실행과 정규화
# ---------------------------------------------------------------------------

def flatten(data, prefix=""):
    """중첩 값을 PHP 형식의 (키, 값) 목록으로 펼칩니다."""
    items = data.items() if isinstance(data, dict) else enumerate(data)
    pairs = []
    for key, value in items:
        name = f"{prefix}[{key}]" if prefix else str(key)
        if isinstance(value, (dict, list)):
            pairs += flatten(value, name)
        elif value is not None:
            pairs.append((name, int(value) if isinstance(value, bool) else value))
    return pairs


def send(side, request, tokens):
    """요청을 보내고 (상태, 헤더, 본문 바이트)를 반환합니다."""
    method, path, auth = request["method"], "/api" + request["path"], request["auth"]
    if path.startswith("/api/.."):
        path = path[len("/api/.."):]
    data = dict(request["data"])
    headers = {"Accept": "application/json", "Host": f"127.0.0.1:{PORTS[side]}"}

    if auth in ("admin", "for", "for2"):
        headers["Authorization"] = f"Bearer {tokens[auth]}"
        data.setdefault("guard", "admin" if auth == "admin" else "foreigner")
    elif auth:
        headers["Authorization"] = auth.replace("kor:", "fake:", 1)

    headers.update(request["headers"])
    headers = {key: value for key, value in headers.items() if value != ""}

    body = None
    if method in ("GET", "DELETE", "OPTIONS"):
        if data:
            path += "?" + urllib.parse.urlencode(flatten(data))
    elif request["files"]:
        boundary = "egzcompareboundary"
        parts = []
        for key, value in flatten(data):
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode())
        for field, filename, mime, content in request["files"]:
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; '
                         f'filename="{filename}"\r\nContent-Type: {mime}\r\n\r\n'.encode() + content + b"\r\n")
        # PHP 는 PATCH 의 multipart 본문 미해석이므로 업로드는 POST 만 사용
        body = b"".join(parts) + f"--{boundary}--\r\n".encode()
        headers["Content-Type"] = f"multipart/form-data; boundary={boundary}"
    elif request["form"]:
        body = urllib.parse.urlencode(flatten(data)).encode()
        headers["Content-Type"] = "application/x-www-form-urlencoded"
    else:
        body = json.dumps(data).encode()
        headers["Content-Type"] = "application/json"

    connection = http.client.HTTPConnection("127.0.0.1", PORTS[side], timeout=120)
    try:
        connection.request(method, urllib.parse.quote(path, safe="/?=&%[]-"), body=body, headers=headers)
        response = connection.getresponse()
        return response.status, {k.lower(): v for k, v in response.getheaders()}, response.read()
    finally:
        connection.close()


DATETIME = re.compile(r"\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d(\.\d+)?Z?")


def normalize_text(text):
    """실행마다 달라지는 값(현재 시각, 토큰, 호스트)만 고정 문자열로 바꿉니다."""
    def mask_now(match):
        # 현재 시각 근처의 값만 형식을 유지한 채 마스킹
        value = dt.datetime.fromisoformat(match.group(0)[:19].replace(" ", "T"))
        for zone in (SEOUL, dt.timezone.utc):
            if abs((dt.datetime.now(zone).replace(tzinfo=None) - value).total_seconds()) < 900:
                return re.sub(r"\d", "#", match.group(0))
        return match.group(0)

    text = re.sub(r"eyJ[\w-]+\.[\w-]+\.[\w-]+", "<jwt>", text)
    text = re.sub(r"\$2y\$\d\d\$[./\w]{53}", "<bcrypt>", text)
    text = re.sub(r"127\.0\.0\.1:888[12]", "HOST", text)
    return DATETIME.sub(mask_now, text)


def xlsx_rows(content):
    """xlsx 의 셀 값을 행 목록으로 반환합니다."""
    space = {"m": "http://schemas.openxmlformats.org/spreadsheetml/2006/main"}
    rows = []
    with zipfile.ZipFile(io.BytesIO(content)) as book:
        shared = []
        if "xl/sharedStrings.xml" in book.namelist():
            root = ET.fromstring(book.read("xl/sharedStrings.xml"))
            shared = ["".join(t.text or "" for t in si.iterfind(".//m:t", space))
                      for si in root.findall("m:si", space)]
        sheets = sorted(n for n in book.namelist() if n.startswith("xl/worksheets/sheet"))
        for sheet in sheets:
            for row in ET.fromstring(book.read(sheet)).iterfind(".//m:row", space):
                values = []
                for cell in row.findall("m:c", space):
                    if cell.get("t") == "inlineStr":
                        values.append("".join(t.text or "" for t in cell.iterfind(".//m:t", space)))
                        continue
                    raw = cell.findtext("m:v", default="", namespaces=space)
                    values.append(shared[int(raw)] if cell.get("t") == "s" else raw)
                rows.append([normalize_text(v) for v in values])
    return rows


def canonical_body(headers, content):
    """본문을 비교 가능한 형태로 바꿉니다."""
    kind = headers.get("content-type", "")
    if content[:2] == b"PK":
        with zipfile.ZipFile(io.BytesIO(content)) as archive:
            if "[Content_Types].xml" not in archive.namelist():
                return {"zip": sorted((i.filename, hashlib.sha1(archive.read(i)).hexdigest()[:12])
                                      for i in archive.infolist())}
        return {"xlsx": xlsx_rows(content)}
    if kind.startswith("image/"):
        return {"binary": hashlib.sha1(content).hexdigest()}
    text = content.decode("utf-8", "replace")
    try:
        parsed = json.loads(text)
    except ValueError:
        if "<html" in text.lower():
            # 화면은 문구와 폼 값만 비교 (프레임워크별 마크업 차이 제외)
            title = re.findall(r"<title>(.*?)</title>", text, re.S)
            fields = sorted(re.findall(r'<input[^>]*type="hidden"[^>]*name="([^"]+)"', text))
            alerts = [normalize_text(a.strip()) for a in re.findall(r"alert\((.*?)\)\s*;", text, re.S)]
            return {"html-title": [t.strip() for t in title], "hidden-fields": fields, "alerts": alerts}
        return {"text": normalize_text(text[:2000])}
    dumped = json.dumps(parsed, ensure_ascii=False, sort_keys=True)
    dumped = re.sub(rf'"sch_for_zoom_pw": "?(?!{SEED_ZOOM_PW})\d{{4}}"?', '"sch_for_zoom_pw": "<rand>"', dumped)
    return {"json": json.loads(normalize_text(dumped)), "key-order": key_order(parsed)}


def key_order(value):
    """JSON 객체의 키 순서를 반환합니다. 배열은 첫 원소만 확인합니다."""
    if isinstance(value, dict):
        return [[k, key_order(v)] for k, v in value.items()]
    if isinstance(value, list):
        return [key_order(value[0])] if value else []
    return None


def mails():
    """Mailpit 에 쌓인 메일을 반환하고 비웁니다."""
    base = f"http://127.0.0.1:{MAIL_PORT}/api/v1"
    with urllib.request.urlopen(f"{base}/messages") as response:
        listing = json.load(response)["messages"]
    result = []
    for item in listing:
        with urllib.request.urlopen(f"{base}/message/{item['ID']}") as response:
            message = json.load(response)
        result.append({
            "from": message["From"]["Address"],
            "to": [to["Address"] for to in message["To"]],
            "subject": message["Subject"],
            "body": normalize_text(" ".join(re.sub(r"<[^>]+>", " ", html.unescape(message["HTML"])).split())),
        })
    urllib.request.urlopen(urllib.request.Request(f"{base}/messages", method="DELETE")).close()
    return result


def db_states(sides):
    """각 DB 의 {테이블: 행} 과 폐기 토큰 수를 한 번의 호출로 읽습니다."""
    sql = ""
    for side in sides:
        for table, order in TABLES.items():
            sql += f"SELECT '@@{side}:{table}';\nSELECT * FROM egz_{side}.{table} ORDER BY {order};\n"
        sql += (f"SELECT '@@{side}:_revoked';\n"
                f"SELECT COUNT(*) FROM egz_{side}.oauth_access_tokens WHERE revoked=1;\n")
    states, current, header = {side: {} for side in sides}, None, None
    for line in mysql(sql).splitlines():
        if line.startswith("@@") and ":" in line:
            side, table = line[2:].split(":")
            current, header = states[side].setdefault(table, []), None
        elif line.startswith("'@@") or line.startswith("@@"):
            continue
        elif header is None:
            header = line.split("\t")
        else:
            row = dict(zip(header, line.split("\t")))
            if "sch_for_zoom_pw" in row and row["sch_for_zoom_pw"] != SEED_ZOOM_PW:
                row["sch_for_zoom_pw"] = "<rand>"
            # remember_token 은 JWT 의 임의 구간이므로 값 유무만 비교
            if row.get("remember_token", "NULL") != "NULL":
                row["remember_token"] = "<token>"
            current.append({k: normalize_text(v) for k, v in row.items()})
    return states


def db_changes(before, after):
    """테이블별 추가/삭제된 행을 반환합니다."""
    changes = {}
    for table in TABLES:
        old = [json.dumps(r, ensure_ascii=False, sort_keys=True) for r in before.get(table, [])]
        new = [json.dumps(r, ensure_ascii=False, sort_keys=True) for r in after.get(table, [])]
        removed = [r for r in old if r not in new]
        added = [r for r in new if r not in old]
        if removed or added:
            changes[table] = {"removed": removed, "added": added}
    return changes


class Runner:
    """시나리오를 양쪽에 실행하고 결과를 모읍니다."""

    HEADERS = ["content-type", "content-disposition", "location", "allow", "cache-control",
               "access-control-allow-origin", "access-control-allow-methods", "access-control-allow-headers",
               "access-control-allow-credentials", "access-control-expose-headers"]

    def __init__(self, work, sides):
        self.work = work
        self.sides = sides
        self.tokens = {}
        self.clean = {}

    def prepare(self):
        """초기 상태로 되돌리고 토큰을 발급한 뒤 그 상태를 기준점으로 저장합니다.

        Raises:
            RuntimeError: 로그인에 실패했을 때 발생합니다.
        """
        logins = {"admin": ("/login/admin", {"account": "oic_yju", "provider": "admins"}),
                  "for": ("/login/foreigner", {"std_for_id": "2000001", "provider": "foreigners"}),
                  "for2": ("/login/foreigner", {"std_for_id": "2000002", "provider": "foreigners"})}
        for side in set(self.sides):
            load(side, self.work / f"base-{side}.sql")
            restore_files(side, f"base-files-{side}")
            tokens = {}
            for role, (path, data) in logins.items():
                status, _, body = send(side, step("POST", path, None, {**data, "password": PASSWORD}), {})
                if status != 200:
                    raise RuntimeError(f"{side} {role} 로그인 실패 {status}: {body[:500]!r}")
                tokens[role] = json.loads(body)["data"]["token"]
            self.tokens[side] = tokens
            (self.work / f"run-{side}.sql").write_text(dump(side))
            snapshot_files(self.work, side, f"run-files-{side}")
        mails()
        self.clean = db_states(set(self.sides))

    def restore(self, side):
        """기준점으로 되돌립니다."""
        load(side, self.work / f"run-{side}.sql")
        restore_files(side, f"run-files-{side}")

    def execute(self, side, steps):
        """한쪽에서 시나리오를 실행하고 요청별 관찰 결과를 반환합니다."""
        observed, form = [], {}
        before_files = file_state(self.work, side)
        state = self.clean[side]
        for request in steps:
            if request.get("from_form"):
                # 직전 화면의 hidden 필드를 그대로 제출
                request = {**request, "data": {**form, **request["data"]}}
            log_file = self.work / side / "storage/logs/laravel.log"
            offset = log_file.stat().st_size if log_file.exists() else 0
            status, headers, body = send(side, request, self.tokens[side])
            form = {k: html.unescape(v) for k, v in re.findall(
                r'type="hidden"\s+name="([^"]+)"\s+value="([^"]*)"', body.decode("utf-8", "replace"))}
            after = db_states([side])[side]
            item = {
                "status": status,
                "headers": {k: normalize_text(headers[k].replace("charset=UTF-8", "charset=utf-8"))
                            for k in self.HEADERS if k in headers},
                "body": canonical_body(headers, body),
                "db": db_changes(state, after),
                "mail": mails(),
            }
            if status >= 500 and log_file.exists():
                with log_file.open(errors="replace") as handle:
                    handle.seek(offset)
                    item["log"] = handle.read(600)
            state = after
            observed.append(item)

        after_files = file_state(self.work, side)
        observed[-1]["files"] = {"removed": sorted(set(before_files.items()) - set(after_files.items())),
                                 "added": sorted(set(after_files.items()) - set(before_files.items()))}
        # 실패한 쓰기 요청도 AUTO_INCREMENT 를 올리므로 GET 이 아니면 항상 복원
        writes = any(request["method"] not in ("GET", "OPTIONS") for request in steps)
        if writes or state != self.clean[side] or before_files != after_files:
            self.restore(side)
        return observed

    def compare(self, name, steps):
        """시나리오 하나를 비교해 차이 목록을 반환합니다."""
        results = [self.execute(side, steps) for side in self.sides]
        differences = []
        for index, (left, right) in enumerate(zip(*results)):
            fields = [f for f in ["status", "headers", "body", "db", "mail", "files"] if left.get(f) != right.get(f)]
            if not fields:
                continue
            request = steps[index]
            differences.append({
                "case": name,
                "step": index + 1,
                "request": f"{request['method']} /api{request['path']}",
                "auth": request["auth"],
                "data": request["data"],
                "fields": fields,
                # 앞 단계가 의도된 변경이면 뒤 단계의 차이는 그 결과
                "category": (differences[0]["category"] if differences and differences[0]["category"].startswith("의도")
                             else classify(request, left, right, fields)),
                "old": {f: left.get(f) for f in fields + ["status"]} | ({"log": left["log"]} if "log" in left else {}),
                "new": {f: right.get(f) for f in fields + ["status"]} | ({"log": right["log"]} if "log" in right else {}),
            })
        return differences


def unordered(value):
    """배열 순서를 무시한 형태로 바꿉니다."""
    if isinstance(value, dict):
        return {k: unordered(v) for k, v in value.items() if k != "key-order"}
    if isinstance(value, list):
        return sorted((unordered(v) for v in value), key=lambda v: json.dumps(v, sort_keys=True, ensure_ascii=False))
    return value


def classify(request, left, right, fields):
    """차이를 README "동작 변경" 기준으로 분류합니다."""
    path = request["path"]
    if path == "/password/update":
        return "의도 추정: 비번 변경은 토큰 소유자만"
    if path == "/korean/account" and request["method"] == "POST" and "@naver" in str(request["auth"]):
        return "의도 추정: 타 도메인 가입 거부"
    if "oauth" in path:
        return "의도 추정: /oauth/* 제거"
    if left["status"] == 500 and right["status"] in (422, 202):
        return "의도 추정: 500 → 422/202"
    if fields == ["body"] and unordered(left["body"]) == unordered(right["body"]):
        return "순서만 다름"
    if fields == ["headers"]:
        return "헤더만 다름"
    return "회귀 의심"


def uncovered_routes(cases):
    """시나리오가 한 번도 호출하지 않은 현 서버의 api 라우트를 반환합니다."""
    routes = json.loads(artisan("new", "route:list", "--json", "--path=api"))
    requests = [(s["method"], "api" + s["path"]) for _, steps in cases for s in steps]
    missing = []
    for route in routes:
        methods = set(route["method"].split("|")) - {"HEAD"}
        pattern = re.compile("^" + re.sub(r"\\\{[^}]+\\\}", "[^/]+", re.escape(route["uri"])) + "$")
        if not any(m in methods and pattern.match(p) for m, p in requests):
            missing.append(f"{route['method']} {route['uri']}")
    return missing


def scheduler_case(runner):
    """daily 스케줄 작업 2개를 실행해 등록 주기와 DB 변화를 비교합니다."""
    observed = []
    for side in runner.sides:
        expressions = podman("exec", "-w", APP_DIR, f"egz-{side}-php", "php", "run_schedule.php").split()
        state = db_states([side])[side]
        observed.append({"status": " ".join(expressions), "db": db_changes(runner.clean[side], state)})
        runner.restore(side)
    left, right = observed
    log(f"scheduler: 변경 테이블 {sorted(left['db'])} / {sorted(right['db'])}")
    if left == right:
        return []
    return [{"case": "scheduler", "step": 1, "request": "schedule:run (daily)", "auth": None, "data": {},
             "fields": ["db"], "category": "회귀 의심", "old": left, "new": right}]


def write_report(work, differences, total, missing):
    """report.json 과 report.md 를 저장합니다."""
    (work / "report.json").write_text(json.dumps(differences, ensure_ascii=False, indent=1))
    lines = ["# 구/현 서버 비교 결과", "",
             f"- 실행: {dt.datetime.now(SEOUL):%Y-%m-%d %H:%M}",
             f"- 시나리오: {total}개, 차이: {len(differences)}건",
             f"- 미호출 라우트: {', '.join(missing) if missing else '없음'}", ""]
    for category in sorted({d["category"] for d in differences}):
        group = [d for d in differences if d["category"] == category]
        lines += [f"## {category} ({len(group)})", "", "| 시나리오 | 요청 | 상태 old→new | 다른 항목 |",
                  "|---|---|---|---|"]
        lines += [f"| {d['case']} #{d['step']} | {d['request']} | {d['old']['status']} → {d['new']['status']} "
                  f"| {', '.join(d['fields'])} |" for d in group]
        lines.append("")
    (work / "report.md").write_text("\n".join(lines))


def compare_all(args):
    """모든 시나리오를 비교하고 보고서를 만듭니다.

    Returns:
        차이가 없으면 0, 있으면 1 을 반환합니다.

    Raises:
        RuntimeError: 환경이 구성되지 않았을 때 발생합니다.
    """
    work = args.workdir
    if not (work / "state.json").exists():
        raise RuntimeError("환경 없음: 먼저 `python3 compare.py up` 실행 필요")
    if json.loads((work / "state.json").read_text())["seeded"] != today().isoformat():
        raise RuntimeError("시드 날짜가 오늘이 아님: `python3 compare.py up` 재실행 필요")

    cases = scenarios()
    cases += variants(cases)
    all_cases = cases
    if args.only:
        cases = [c for c in cases if args.only in c[0]]

    runner = Runner(work, ["old", "old"] if args.self_check else ["old", "new"])
    runner.prepare()
    differences = []
    for number, (name, steps) in enumerate(cases, 1):
        try:
            found = runner.compare(name, steps)
        except Exception as error:
            found = [{"case": name, "step": 0, "request": steps[0]["path"], "auth": None, "data": {},
                      "fields": ["error"], "category": "실행 오류", "old": {"status": "-", "error": str(error)},
                      "new": {"status": "-"}}]
            for side in set(runner.sides):
                runner.restore(side)
        differences += found
        mark = f"차이 {len(found)}" if found else "ok"
        log(f"{number}/{len(cases)} {name}: {mark}")

    if not args.only or "scheduler" in args.only:
        differences += scheduler_case(runner)

    missing = [] if args.self_check else uncovered_routes(all_cases)
    write_report(work, differences, len(cases), missing)
    log(f"차이 {len(differences)}건. 보고서: {work / 'report.md'}")
    return 1 if differences else 0


def main():
    """명령행 인자를 해석해 실행합니다."""
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("command", nargs="?", default="all", choices=["all", "up", "run", "down"])
    parser.add_argument("--old", type=Path, default=HERE / "E_Global_Zone_backend", help="구 저장소 경로")
    parser.add_argument("--new", type=Path, default=HERE / "migrate-to-latest", help="현 저장소 경로")
    parser.add_argument("--workdir", type=Path, default=Path(tempfile.gettempdir()) / "egz-compare")
    parser.add_argument("--only", help="이름에 이 문자열이 있는 시나리오만 실행")
    parser.add_argument("--self-check", action="store_true", help="구 서버끼리 비교해 오탐 확인")
    args = parser.parse_args()
    args.old, args.new, args.workdir = args.old.resolve(), args.new.resolve(), args.workdir.resolve()

    if args.command == "down":
        down()
        return 0
    if args.command == "up":
        up(args)
        return 0
    if args.command == "run":
        return compare_all(args)
    up(args)
    try:
        return compare_all(args)
    finally:
        down()


if __name__ == "__main__":
    sys.exit(main())
