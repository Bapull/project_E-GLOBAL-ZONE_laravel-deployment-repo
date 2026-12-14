# E-GLOBAL Zone backend server

## Stacks

- Laravel 13
- PHP ^8.6

## Issue

1. 스케줄 excel 출력 방식 수정 필요

## WARNING

기존 Laravel 6 백엔드와 많은 차이가 있습니다.
배포 전 아래 사항들을 반드시 확인하십시오!

1. 사전: **DB 백업 후** compose repo 구성 교체
2. 환경변수: `APP_ENV=production`, `HOLIDAY_API_KEY`, `MAIN_URL`, `ADMIN_URL`, `RESET_URL`, `MAIL_USERNAME` 설정.
   `MAIL_DRIVER` → `MAIL_MAILER`로 이름 변경
3. 설치: `composer install --no-dev` (`_boost/browser-logs` 라우트 노출 방지)
4. DB/Passport: `migrate` 1회 (oauth 테이블만 재생성, 업무 데이터 유지) → `passport:keys` → admins·foreigners용
   `passport:client --personal`
5. 배포 후 전 사용자 재로그인 필요
6. 동작 변경
    - 비번 변경은 토큰 소유자만 가능
    - `g.yju.ac.kr` 외 메일의 한국인 가입 거부
    - `/oauth/*` 라우트 제거, 중복 라우트명 변경
    - 옛 500 일부가 422/202로 변경, 정렬 키가 같은 행의 순서는 달라질 수 있음
7. 기타
    - 비번 초기화 메일 수신자는 `MAIL_USERNAME`. 비어 있으면 202 실패
    - 공휴일 API는 `HOLIDAY_API_KEY` 필요 (비우면 500)
