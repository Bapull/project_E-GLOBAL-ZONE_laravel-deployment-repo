<?php

use App\Http\Controllers\DataExportController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\ForeignerController;
use App\Http\Controllers\KoreanController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\MailController;
use App\Http\Controllers\NoticeController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\RestrictKoreanController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\SchedulesResultImgController;
use App\Http\Controllers\SectionController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\WorkStudentForeignerController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

// 관리자, 유학생 미들웨어 적용
Route::middleware('auth.multi')->group(static function (): void {
    Route::post('logout', [LoginController::class, 'logout'])->name('auth.logout');

    /* 관리자 라우터 */
    Route::prefix('/admin')->group(function (): void {

        Route::get('holiday', [ScheduleController::class, 'index_holiday']);

        /* 유학생 관리 */
        Route::prefix('/foreigner')->group(function (): void {
            /** 특정 유학생 학번으로 정보 조회 */
            Route::post('search', [ForeignerController::class, 'search_std_for_data'])->name('foreigners.search_std_for_data');

            /** 특정 유학생 정보 조회 */
            Route::get('', [ForeignerController::class, 'show'])->name('foreigners.show');

            /** 해당 학기 미등록 유학생 정보 조회 */
            Route::get('no_work/{sect_id}', [WorkStudentForeignerController::class, 'work_std_for_not_registered_index_by_sect'])->name('foreigners.std_for_index_no_data_by_sect');

            /** 학생정보 CSV 파일 다운로드 */
            // Route::get('data/{id}', [ForeignerController::class, 'csv'])->name('foreigners.csv');

            /* 학기별 유학생 관리 */
            Route::prefix('work')->group(function (): void {
                /** 학기별 전체 유학생 정보 조회 */
                Route::get('{sect_id}', [WorkStudentForeignerController::class, 'work_std_for_registered_index_by_sect'])->name('foreigners.index');

                /** 해당 학기 특정 날짜로 부터 등록되지 않은 근로 유학생 정보 조회 */
                Route::get('/special/{sect_id}', [WorkStudentForeignerController::class, 'work_std_for_registered_index_by_date'])->name('foreigners.index_by_date');

                /** 학기별 유학생 등록 */
                Route::post('{sect_id}', [WorkStudentForeignerController::class, 'store'])->name('foreigners.store');

                /** 학기별 유학생 삭제 */
                Route::delete('{work_list_id}', [WorkStudentForeignerController::class, 'destroy'])->name('foreigners.destroy');
            });

            /* 유학생 계정 관리 */
            Route::prefix('account')->group(function (): void {
                /** 유학생 계정 생성 (회원가입) */
                Route::post('', [ForeignerController::class, 'store'])->name('foreigners.registerAccount');

                /** 유학생 계정 정보 변경 */
                Route::patch('update/{std_for_id}', [ForeignerController::class, 'update'])->name('foreigners.update');

                /** 유학생 비밀번호 변경 */
                Route::patch('{std_for_id}', [ForeignerController::class, 'updateAccount'])->name('foreigners.updateAccount');

                /** 유학생 계정 삭제 */
                Route::delete('{std_for_id}', [ForeignerController::class, 'destroyAccount'])->name('foreigners.destroyAccount');

                /** 유학생 즐겨찾기 등록 & 해제 */
                Route::get('{std_for_id}', [ForeignerController::class, 'set_std_for_favorite'])->name('foreigners.set_std_for_favorite');
            });
        });

        /* 한국인학생 관리 */
        Route::prefix('/korean')->group(function (): void {
            /** 전체 한국인 학생 정보 조회 */
            Route::get('', [KoreanController::class, 'index'])->name('koreans.index');

            /** 특정 한국인 학생 정보 조회 */
            Route::post('', [KoreanController::class, 'search_std_kor_data_res'])->name('koreans.search_std_kor_data_res');

            /** 학년도별 학생정보 CSV 파일 다운로드 */
            // Route::get('data/{id}', [KoreanController::class, 'csv'])->name('koreans.csv');

            /* 한국인학생 계정 관리 */
            Route::prefix('account')->group(function (): void {
                /** 계정 등록 - 대기 명단 조회 */
                Route::get('', [KoreanController::class, 'indexApproval'])->name('koreans.indexApproval');

                /** 계정 등록 - 승인 */
                Route::patch('', [KoreanController::class, 'updateApproval'])->name('koreans.updateApproval');

                /** 계정 삭제 */
                Route::delete('{std_kor_id}', [KoreanController::class, 'destroyAccount'])->name('koreans.destroyAccount');
            });

            /* 이용제한 한국인 학생 관리 */
            Route::prefix('restrict')->group(function (): void {
                /** 이용제한 학생 조회 */
                Route::get('', [RestrictKoreanController::class, 'index'])->name('koreans.indexRestrict');

                /** 이용제한 등록 */
                Route::post('', [RestrictKoreanController::class, 'register'])->name('koreans.registerRestrict');

                /** 이용제한 해제 */
                Route::patch('{restrict_id}', [RestrictKoreanController::class, 'update'])->name('koreans.updateRestrict');
            });
        });

        /* 학기 관리 라우터 */
        Route::prefix('/section')->group(function (): void {
            /** 년도별 등록된 전체 학기 목록 조회 */
            Route::get('', [SectionController::class, 'index'])->name('sections.index');

            /** 학기 등록 */
            Route::post('', [SectionController::class, 'store'])->name('sections.store');

            /** 학기 수정 */
            Route::patch('{sect_id}', [SectionController::class, 'update'])->name('sections.update');

            /** 학기 삭제 */
            Route::delete('{sect_id}', [SectionController::class, 'destroy'])->name('sections.destroy');

            /* 해당 학기의 가장 마지막 스케줄 날짜 리턴 */
            Route::get('/lastday/{sect_id}', [SectionController::class, 'last_schedule_date_by_sect'])->name('sections.last_schedule_date_by_sect');
        });

        /* 스케줄 관리 라우터 */
        Route::prefix('/schedule')->group(function (): void {
            /* 특정 날짜 전체 유학생 스케줄 조회 */
            Route::get('', [ScheduleController::class, 'showForeignerSchedules'])->name('schedules.showForeignerSchedules');

            /* 스케줄 등록 && 학기 수정 후 스케줄 등록 */
            Route::post('', [ScheduleController::class, 'store'])->name('schedules.store');

            /* 해당 학기 해당 유학생 전체 스케줄 삭제 */
            Route::delete('', [ScheduleController::class, 'destroy_all_schedule'])->name('schedules.destroy_all_schedule');

            /* 해당 날짜 해당 유학생 전체 스케줄 삭제 */
            Route::delete('/date', [ScheduleController::class, 'destroy_by_date'])->name('schedules.destroy_by_date');

            /* 입력받은 시작 날짜부터 학기 종료일까지의 전체 스케줄 삭제 */
            Route::delete('/special/{sect_id}', [ScheduleController::class, 'destroy_for_schedules_from_special_date_to_section_end_date'])->name('schedules.destroy_for_schedules_from_special_date_to_section_end_date');

            /* 특정 스케줄 추가 */
            Route::post('some', [ScheduleController::class, 'store_some_schedule'])->name('schedules.store_some_schedule');

            /* 특정 스케줄 업데이트 */
            Route::patch('some/{sch_id}', [ScheduleController::class, 'update'])->name('schedules.update');

            /* 특정 스케줄 온/오프라인 변경 */
            Route::patch('update_online_offline_location/{sch_id}', [ScheduleController::class, 'update_online_offline_location'])->name('schedules.update_online_offline_location');

            /* 특정 스케줄 삭제 */
            Route::delete('some/{sch_id}', [ScheduleController::class, 'destroy'])->name('schedules.destroy');

            /* 해당 스케줄 학생 추가 */
            Route::post('add/{sch_id}', [ReservationController::class, 'add_kor_schedule_by_admin'])->name('reservations.add_kor_schedule_by_admin');

            /* 해당 스케줄 학생 삭제 */
            Route::delete('add/{res_id}', [ReservationController::class, 'destroy_kor_reservation_by_admin'])->name('reservations.destroy_kor_reservation_by_admin');

            /* 스케줄 관련 미입력 관리 라우터 */
            /** 해당 날짜 출석 결과 미입력건 조회 */
            Route::get('uninputed/{date}', [ScheduleController::class, 'indexUninputedList'])->name('schedules.indexUninputedList');

            /** 해당 날짜 출석 결과 (승인, 미승인)건 조회 */
            Route::get('unapproved/{date}', [ScheduleController::class, 'indexApprovedList'])->name('schedules.indexApprovedList');

            /** 완료된 스케줄의 사진 불러오기 */
            Route::get('image/{sch_id}', [SchedulesResultImgController::class, 'index_result_img'])->name('schedulesresultimgs.index_result_img');

            /** 출석 결과 미승인 건 승인 */
            Route::patch('approval/{sch_id}', [ScheduleController::class, 'updateApprovalOfUnapprovedCase'])->name('schedules.updateApprovalOfUnapprovedCase');

            /* 출석 결과 완료 된 학생의 상태 변경 로직 */
            Route::patch('update/{sch_id}', [ScheduleController::class, 'update_attendance_result']);

            /* 장소 업데이트 */
            Route::patch('location/{sch_id}', [ScheduleController::class, 'update_sch_location'])->name('schedules.update_location');
        });

        /* 계열 / 학과 관리 라우터 */
        Route::prefix('/department')->group(function (): void {
            /** 계열 & 학과 등록 */
            Route::post('', [DepartmentController::class, 'store'])->name('departments.store');

            /** 계열 & 학과 이름 변경 */
            Route::patch('{dept_id}', [DepartmentController::class, 'update'])->name('departments.update');

            /** 계열 & 학과 삭제 */
            Route::delete('{dept_id}', [DepartmentController::class, 'destroy'])->name('departments.destroy');
        });

        /* 환경변수 관리 라우터 */
        Route::prefix('/setting')->group(function (): void {
            /** 등록된 환경변수 조회 */
            Route::get('', [SettingController::class, 'index'])->name('settings.index');

            /** 환경변수 저장 */
            Route::post('', [SettingController::class, 'store'])->name('settings.store');

            /** 한국인 && 유학생 정보 초기화 */
            Route::get('/reset', [SettingController::class, 'reset_restriction_info'])->name('settings.reset_restriction_info');
        });

        // <<-- DataExport : DB 엑셀 출력
        Route::prefix('export')->group(function (): void {
            Route::get('department', [DataExportController::class, 'export_dept']);
            Route::get('korean', [DataExportController::class, 'export_std_kor']);
            Route::get('foreigner', [DataExportController::class, 'export_std_for']);
            Route::get('foreigner/sect/{sect_id}', [DataExportController::class, 'export_std_for_by_section']);
            Route::get('schedule', [DataExportController::class, 'export_sch_by_date']);
            Route::get('reservation', [DataExportController::class, 'export_res_by_date']);
        });
        // -->>

        // <<-- DataExportImg : 결과 이미지 Zip 저장
        Route::prefix('export')->group(function (): void {
            Route::get('result/{sect_id}', [DataExportController::class, 'export_result_img']);
        });
        // -->>

        /** 해당 스케줄 신청 학생 명단 조회 */
        Route::get('reservation/{sch_id}', [ReservationController::class, 'std_for_show_res_by_id'])->name('reservations.showReservation');

        /** 해당 스케줄 신청 학생 명단 승인 */
        Route::patch('reservation/permission/{sch_id}', [ReservationController::class, 'std_for_update_res_permission'])->name('reservations.updateReservaion');

        /** 공지사항 작성 */
        Route::post('notice', [NoticeController::class, 'store']);

        /** 공지사항 삭제 */
        Route::delete('notice/{noti_id}', [NoticeController::class, 'destroy']);
    });

    /* 유학생 라우터 */
    Route::prefix('foreigner')->group(function (): void {
        /* 유학생 - 특정 기간 개인 스케줄 조회 */
        Route::get('schedule', [ScheduleController::class, 'std_for_show_sch_by_date'])->name('schedules.show');

        /** 유학생 비밀번호 변경 */
        Route::patch('/password', [ForeignerController::class, 'updateAccount'])->name('foreigners.updatePassword');

        /* 예약 관련 */
        Route::prefix('reservation')->group(function (): void {
            /** 해당 스케줄 신청 학생 명단 조회 */
            Route::get('{sch_id}', [ReservationController::class, 'std_for_show_res_by_id'])->name('reservations.showReservationByForeigner');

            /** 해당 스케줄 신청 학생 명단 승인 */
            Route::patch('permission/{sch_id}', [ReservationController::class, 'std_for_update_res_permission'])->name('reservations.updateReservationByForeigner');

            /** 해당 스케줄 출석 결과 입력 */
            Route::post('result/{sch_id}', [ReservationController::class, 'std_for_input_sch_result'])->name('reservations.inputResult');
        });
    });
});

// 한국인 학생 미들웨어 적용
Route::middleware('auth.korean')->group(function (): void {
    /* 한국인학생 라우터 */
    Route::prefix('/korean')->group(function (): void {
        /* 한국인학생 - 현재 날짜 기준 스케줄 조회 */
        Route::get('schedule', [ScheduleController::class, 'index'])->name('schedules.index');

        // ID 값으로 스케줄 정보 조회
        Route::get('schedule/{sch_id}', [ScheduleController::class, 'std_kor_show_sch'])->name('schedules.show_schedule_by_id');

        /** 참석한 학기 목록 조회 */
        Route::get('section', [SectionController::class, 'std_kor_attendanced_index'])->name('section.std_kor_attendanced_index');

        /** 해당 학기 랭킹(백분율) 조회 */
        Route::get('section/rank/{sect_id}', [ReservationController::class, 'std_kor_show_rank_by_sect'])->name('reservations.std_kor_show_rank_by_sect');

        /** 등록된 환경변수 조회 */
        Route::get('setting', [SettingController::class, 'index'])->name('settings.indexForKorean');

        /* 예약 관련 */
        Route::prefix('reservation')->group(function (): void {
            /** 해당 날짜 기준 진행중인 예약 조회 */
            Route::get('', [ReservationController::class, 'std_kor_show_res_prgrs'])->name('reservations.show');

            /** 예약 신청 */
            Route::post('{sch_id}', [ReservationController::class, 'std_kor_store_res'])->name('reservations.store');

            /** 내 예약 일정 삭제 */
            Route::delete('{res_id}', [ReservationController::class, 'std_kor_destroy_res'])->name('reservations.destroy');

            /** 학기별 미팅 목록 결과 조회 */
            Route::get('/result', [ReservationController::class, 'std_kor_show_res_by_sect'])->name('reservations.showResultBySect');
        });
    });
});

// 공용 라우터
/** 로그인 */
Route::prefix('login')->group(static function (): void {
    Route::post('admin', [LoginController::class, 'login_admin'])->name('login.login_admin');
    Route::post('foreigner', [LoginController::class, 'login_std_for'])->name('login.login_std_for');
    Route::post('korean', [LoginController::class, 'login_std_kor'])->name('login.login_std_kor');
});

/** 관리자 비밀번호 초기화 */
Route::prefix('reset')->group(function (): void {
    Route::post('/', [MailController::class, 'request_reset']);
    Route::get('/', [MailController::class, 'run_reset']);
});

/** 한국인 학생 계정 생성 (회원가입) */
Route::post('korean/account', [KoreanController::class, 'registerAccount'])->name('koreans.registerAccount');

/** 등록된 계열 & 학과 목록 조회 */
Route::get('department', [DepartmentController::class, 'index'])->name('departments.index');

Route::post('/password/update', [LoginController::class, 'update_password_url']);

/** 공지사항 불러오기 */
Route::get('notice', [NoticeController::class, 'index']);

/** 공지사항 이미지 불러오기 */
Route::get('notice/{noti_id}', [NoticeController::class, 'index_imgs']);

/* 줌 접속 정보 업데이트 */
Route::post('/schedule/update/{sch_id}/zoom-link', [ScheduleController::class, 'update_sch_for_zoom_link']);
