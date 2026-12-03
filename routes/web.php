<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\JournalSwitchController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\OrcidController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegistrationController;
use App\Http\Controllers\Auth\RoleSwitchController;
use App\Http\Controllers\Author\AuthorSubmissionController;
use App\Http\Controllers\Copyeditor\CopyeditorSubmissionController;
use App\Http\Controllers\EditorialMediationController;
use App\Http\Controllers\Eic\EditorInChiefController;
use App\Http\Controllers\JournalManager\JournalManagerController;
use App\Http\Controllers\LayoutEditor\LayoutEditorSubmissionController;
use App\Http\Controllers\OaiPmhController;
use App\Http\Controllers\Proofreader\ProofreaderSubmissionController;
use App\Http\Controllers\PublicationPermissionController;
use App\Http\Controllers\PublicJournalController;
use App\Http\Controllers\Reviewer\ReviewerController;
use App\Http\Controllers\SectionEditor\SectionEditorController;
use App\Http\Controllers\SysAdmin\SysAdminController;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// Portal Publik Jurnal SIRIDA (Aktor 1: Public User - UC-03 & UC-04)
Route::name('journal.')->group(function () {
    Route::get('/', [PublicJournalController::class, 'index'])->name('index');
    Route::get('/cover', [PublicJournalController::class, 'showJournalCover'])->name('cover');
    Route::get('/articles/search', [PublicJournalController::class, 'search'])->name('articles.search');
    Route::get('/articles/{slugOrId}', [PublicJournalController::class, 'showArticle'])->name('articles.show');
    Route::get('/articles/{slugOrId}/galleys/{galleyId}/download', [PublicJournalController::class, 'downloadGalley'])->name('articles.galleys.download');
    Route::get('/articles/{slugOrId}/cite/{format}', [PublicJournalController::class, 'exportCitation'])->name('articles.cite');

    // Edisi & Arsip Publik (Issues & Archives)
    Route::get('/issues/current', [PublicJournalController::class, 'currentIssue'])->name('issues.current');
    Route::get('/issues/{id}', [PublicJournalController::class, 'showIssue'])->name('issues.show');
    Route::get('/archives', [PublicJournalController::class, 'archives'])->name('archives');
    Route::get('/journals', [PublicJournalController::class, 'journalsDirectory'])->name('journals.index');

    // Informasi Jurnal & Kebijakan Redaksi (About & Policies)
    Route::get('/about', [PublicJournalController::class, 'about'])->name('about');
    Route::get('/about/editorial-team', [PublicJournalController::class, 'editorialTeam'])->name('about.editorial-team');
    Route::get('/about/policies', [PublicJournalController::class, 'policies'])->name('about.policies');
    Route::get('/about/submissions', [PublicJournalController::class, 'submissionsGuide'])->name('about.submissions');
    Route::get('/about/submissions/template', [PublicJournalController::class, 'downloadAuthorGuideline'])->name('about.submissions.template');
    Route::get('/about/contact', [PublicJournalController::class, 'contact'])->name('about.contact');

    // Pengumuman Publik (Announcements)
    Route::get('/announcements', [PublicJournalController::class, 'announcements'])->name('announcements.index');
    Route::get('/announcements/{id}', [PublicJournalController::class, 'showAnnouncement'])->name('announcements.show');
});

// Antarmuka pemanenan metadata OAI-PMH 2.0 untuk agregator/indeksator (NF Interoperabilitas)
Route::match(['get', 'post'], '/oai', OaiPmhController::class)->middleware('throttle:oai')->name('oai');

Route::middleware(['guest', 'throttle:identity'])->group(function () {
    Route::get('/password/forgot', [PasswordResetController::class, 'requestForm'])->name('password.request');
    Route::post('/password/forgot', [PasswordResetController::class, 'send'])->name('password.email');
    Route::get('/password/reset/{token}', [PasswordResetController::class, 'resetForm'])->name('password.reset');
    Route::post('/password/reset', [PasswordResetController::class, 'reset'])->name('password.update');
});

// Autentikasi Pengguna (Login & Logout)
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
});

Route::middleware('throttle:identity')->group(function () {
    Route::get('/register', [RegistrationController::class, 'form'])->name('register');
    Route::post('/register', [RegistrationController::class, 'register'])->name('register.store');
    Route::get('/register/check-email', [RegistrationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verify', [RegistrationController::class, 'verificationForm'])->name('verification.form');
    Route::post('/email/verify', [RegistrationController::class, 'verify'])->name('verification.verify');
    Route::post('/email/resend', [RegistrationController::class, 'resend'])->name('verification.resend');
});

// ORCID OAuth: callback tanpa middleware auth karena dipakai juga untuk login (intent disimpan di sesi).
Route::get('/auth/orcid/login', [OrcidController::class, 'login'])->middleware(['guest', 'throttle:login'])->name('orcid.login');
Route::get('/auth/orcid/callback', [OrcidController::class, 'callback'])->middleware('throttle:login')->name('orcid.callback');

Route::middleware('auth')->group(function () {
    Route::get('/account/orcid', [OrcidController::class, 'show'])->name('orcid.show');
    Route::get('/auth/orcid/link', [OrcidController::class, 'link'])->name('orcid.link');
    Route::delete('/account/orcid', [OrcidController::class, 'destroy'])->name('orcid.unlink');
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
    Route::post('/auth/switch-role', [RoleSwitchController::class, 'switchRole'])->name('role.switch');
    Route::post('/auth/switch-journal', [JournalSwitchController::class, 'switchJournal'])->name('journal.switch');
});

// Portal Penulis (Author Submissions & Management) - Wajib Autentikasi
Route::middleware(['auth', 'role.access:author'])->prefix('author')->name('author.')->group(function () {
    Route::get('/submissions', [AuthorSubmissionController::class, 'index'])->name('submissions.index');
    Route::get('/submissions/create', [AuthorSubmissionController::class, 'create'])->name('submissions.create');
    Route::get('/submissions/sections', [AuthorSubmissionController::class, 'sectionsApi'])->name('submissions.sections');
    Route::post('/submissions/upload-session', [AuthorSubmissionController::class, 'createUploadSession'])->middleware('throttle:10,1')->name('submissions.upload-session');
    Route::post('/submissions', [AuthorSubmissionController::class, 'store'])->name('submissions.store');
    Route::get('/submissions/export-csv', [AuthorSubmissionController::class, 'exportCsv'])->name('submissions.export');
    Route::post('/submissions/{id}/publication-permission', PublicationPermissionController::class)->name('submissions.permission');
    Route::get('/submissions/{id}', [AuthorSubmissionController::class, 'show'])->name('submissions.show');
    Route::post('/submissions/{id}/withdraw', [AuthorSubmissionController::class, 'withdraw'])->name('submissions.withdraw');
    Route::post('/submissions/{id}/revisions', [AuthorSubmissionController::class, 'storeRevision'])->name('submissions.revisions.store');
    Route::post('/submissions/{id}/payment', [AuthorSubmissionController::class, 'uploadPayment'])->name('submissions.payment.store');
    Route::get('/submissions/{id}/payment/proof', [AuthorSubmissionController::class, 'downloadPaymentProof'])->name('submissions.payment.proof');
    Route::get('/submissions/{id}/payment/receipt', [AuthorSubmissionController::class, 'showPaymentReceipt'])->name('submissions.payment.receipt');
    Route::get('/submissions/{id}/galleys/{galleyId}/download', [AuthorSubmissionController::class, 'downloadProofreadGalley'])->name('submissions.galleys.download');
    Route::post('/submissions/{id}/galleys/{galleyId}/approve', [AuthorSubmissionController::class, 'approveProofreadGalley'])->name('submissions.galleys.approve');
    Route::get('/submissions/{id}/files/{fileId}/download', [AuthorSubmissionController::class, 'downloadFile'])->name('submissions.files.download');
});

// Portal Editor-in-Chief (Pemimpin Redaksi) - Wajib Autentikasi (UC-10, UC-11, UC-12)
Route::middleware(['auth', 'role.access:editor_in_chief'])->prefix('eic')->name('eic.')->group(function () {
    Route::get('/', [EditorInChiefController::class, 'dashboard'])->name('dashboard');
    Route::get('/guidelines', [EditorInChiefController::class, 'guidelines'])->name('guidelines');
    Route::get('/submissions', [EditorInChiefController::class, 'index'])->name('submissions.index');
    Route::post('/submissions/{id}/publication-permission', PublicationPermissionController::class)->name('submissions.permission');
    Route::get('/submissions/{id}', [EditorInChiefController::class, 'show'])->name('submissions.show');
    Route::get('/submissions/{id}/editors/search', [EditorInChiefController::class, 'searchEditors'])->name('submissions.editors.search');
    Route::post('/submissions/{id}/escalations/{escalationId}/resolve', [EditorialMediationController::class, 'resolve'])->name('submissions.escalations.resolve');
    Route::get('/submissions/{id}/files/{fileId}/download', [EditorInChiefController::class, 'downloadFile'])->name('submissions.files.download');
    Route::post('/submissions/{id}/desk-review', [EditorInChiefController::class, 'storeDeskReview'])->name('submissions.desk-review');
    Route::post('/submissions/{id}/assign-editor', [EditorInChiefController::class, 'assignEditor'])->name('submissions.assign-editor');
    Route::post('/submissions/{id}/assign-copyeditor', [EditorInChiefController::class, 'assignCopyeditor'])->name('submissions.assign-copyeditor');
    Route::post('/submissions/{id}/decision', [EditorInChiefController::class, 'storeDecision'])->name('submissions.decision');
    Route::post('/submissions/{id}/approve-galley', [EditorInChiefController::class, 'approveGalley'])->name('submissions.approve-galley');
    Route::get('/submissions/{id}/payment/proof', [EditorInChiefController::class, 'downloadPaymentProof'])->name('submissions.payment.proof');
    Route::post('/submissions/{id}/payment/verify', [EditorInChiefController::class, 'verifyPayment'])->name('submissions.payment.verify');
    Route::post('/submissions/{id}/payment/reject', [EditorInChiefController::class, 'rejectPayment'])->name('submissions.payment.reject');
    Route::post('/submissions/{id}/payment/waive', [EditorInChiefController::class, 'waivePayment'])->name('submissions.payment.waive');
});

// Portal Section Editor (Editor Bagian - UC-11 Telaah & Penugasan Reviewer)
Route::middleware(['auth', 'role.access:section_editor'])->prefix('section-editor')->name('section-editor.')->group(function () {
    Route::get('/', [SectionEditorController::class, 'dashboard'])->name('dashboard');
    Route::get('/guidelines', [SectionEditorController::class, 'guidelines'])->name('guidelines');
    Route::get('/submissions', [SectionEditorController::class, 'index'])->name('submissions.index');
    Route::get('/submissions/{id}', [SectionEditorController::class, 'show'])->name('submissions.show');
    Route::post('/submissions/{id}/escalations/{escalationId}/resolve', [EditorialMediationController::class, 'resolve'])->name('submissions.escalations.resolve');
    Route::get('/submissions/{id}/files/{fileId}/download', [SectionEditorController::class, 'downloadFile'])->name('submissions.files.download');
    Route::post('/submissions/{id}/rounds', [SectionEditorController::class, 'storeRound'])->name('rounds.store');
    Route::post('/rounds/{roundId}/assign-reviewer', [SectionEditorController::class, 'assignReviewer'])->name('reviewers.assign');
    Route::post('/assignments/{assignmentId}/cancel', [SectionEditorController::class, 'cancelAssignment'])->name('assignments.cancel');
    Route::post('/assignments/{assignmentId}/reminder', [SectionEditorController::class, 'sendReminder'])->name('assignments.reminder');
    Route::post('/extensions/{extensionId}/decide', [SectionEditorController::class, 'decideExtension'])->name('extensions.decide');
    Route::post('/rounds/{roundId}/recommendation', [SectionEditorController::class, 'submitRecommendation'])->name('rounds.recommendation');
    Route::get('/submissions/{id}/payment/proof', [SectionEditorController::class, 'downloadPaymentProof'])->name('submissions.payment.proof');
    Route::post('/submissions/{id}/payment/verify', [SectionEditorController::class, 'verifyPayment'])->name('submissions.payment.verify');
    Route::post('/submissions/{id}/payment/reject', [SectionEditorController::class, 'rejectPayment'])->name('submissions.payment.reject');
    Route::post('/submissions/{id}/payment/waive', [SectionEditorController::class, 'waivePayment'])->name('submissions.payment.waive');
});

// Portal Mitra Bestari (Peer Reviewer - UC-08 Undangan & UC-09 Evaluasi Telaah)
Route::middleware(['auth', 'role.access:reviewer'])->prefix('reviewer')->name('reviewer.')->group(function () {
    Route::get('/', [ReviewerController::class, 'dashboard'])->name('dashboard');
    Route::get('/guidelines', [ReviewerController::class, 'guidelines'])->name('guidelines');
    Route::get('/assignments', [ReviewerController::class, 'index'])->name('assignments.index');
    Route::get('/assignments/{id}', [ReviewerController::class, 'show'])->name('assignments.show');
    Route::get('/assignments/{id}/files/{fileId}/download', [ReviewerController::class, 'downloadFile'])->name('files.download');
    Route::post('/assignments/{id}/respond', [ReviewerController::class, 'respond'])->name('assignments.respond');
    Route::post('/assignments/{id}/extension', [ReviewerController::class, 'requestExtension'])->name('assignments.extension');
    Route::post('/assignments/{id}/draft', [ReviewerController::class, 'saveDraft'])->name('assignments.draft');
    Route::post('/assignments/{id}/submit', [ReviewerController::class, 'submitReview'])->name('assignments.submit');
});

// Portal Copy Editor (Ruang Kerja Produksi & Dialog Transaksional)
Route::middleware(['auth', 'role.access:copyeditor'])->prefix('copyeditor')->name('copyeditor.')->group(function () {
    Route::get('/', function () {
        return redirect()->route('copyeditor.submissions.index');
    })->name('dashboard');
    Route::get('/submissions', [CopyeditorSubmissionController::class, 'index'])->name('submissions.index');
    Route::get('/submissions/{id}', [CopyeditorSubmissionController::class, 'show'])->name('submissions.show');
    Route::get('/guidelines', [CopyeditorSubmissionController::class, 'guidelines'])->name('guidelines');
    Route::get('/catalog', [CopyeditorSubmissionController::class, 'catalog'])->name('catalog');
    Route::post('/upload', [CopyeditorSubmissionController::class, 'uploadFile'])->name('upload');
    Route::post('/request-approval', [CopyeditorSubmissionController::class, 'requestApproval'])->name('request-approval');
    Route::post('/escalate', [CopyeditorSubmissionController::class, 'submitEscalation'])->name('escalate');
    Route::post('/complete-handoff', [CopyeditorSubmissionController::class, 'completeHandoff'])->name('complete-handoff');
    Route::get('/files/{id}/download', [CopyeditorSubmissionController::class, 'downloadFile'])->withoutMiddleware('role.access:copyeditor')->name('files.download');
    Route::post('/author-decision', [CopyeditorSubmissionController::class, 'authorDecision'])->withoutMiddleware('role.access:copyeditor')->name('author-decision');
    Route::post('/resolve-escalation', [CopyeditorSubmissionController::class, 'resolveEscalation'])->withoutMiddleware('role.access:copyeditor')->name('resolve-escalation');
});

// Portal Layout Editor (Produksi Galai Publikasi & Proofreading)
Route::middleware(['auth', 'role.access:layout_editor'])->prefix('layouteditor')->name('layouteditor.')->group(function () {
    Route::get('/', function () {
        return redirect()->route('layouteditor.submissions.index');
    })->name('dashboard');
    Route::get('/submissions', [LayoutEditorSubmissionController::class, 'index'])->name('submissions.index');
    Route::get('/submissions/{id}', [LayoutEditorSubmissionController::class, 'show'])->name('submissions.show');
    Route::get('/guidelines', [LayoutEditorSubmissionController::class, 'guidelines'])->name('guidelines');
    Route::post('/upload-galley', [LayoutEditorSubmissionController::class, 'uploadGalley'])->name('upload-galley');
    Route::post('/resolve-note', [LayoutEditorSubmissionController::class, 'resolveNote'])->name('resolve-note');
    Route::post('/request-proofread', [LayoutEditorSubmissionController::class, 'requestProofread'])->name('request-proofread');
    Route::post('/escalate', [LayoutEditorSubmissionController::class, 'submitEscalation'])->name('escalate');
    Route::post('/request-final-approval', [LayoutEditorSubmissionController::class, 'requestFinalApproval'])->name('request-final-approval');
    Route::get('/galleys/{id}/download', [LayoutEditorSubmissionController::class, 'downloadGalley'])->name('galleys.download');
    Route::get('/files/{id}/download', [LayoutEditorSubmissionController::class, 'downloadFile'])->name('files.download');
});

// Portal Journal Manager (Tata Kelola Edisi, Tim Redaksi & Kebijakan)
Route::middleware(['auth', 'role.access:manager'])->prefix('journalmanager')->name('journalmanager.')->group(function () {
    Route::get('/', function () {
        return redirect()->route('journalmanager.issues.index');
    })->name('dashboard');

    // 1. Edisi & Terbitan (Issues)
    Route::get('/issues', [JournalManagerController::class, 'issues'])->name('issues.index');
    Route::post('/issues', [JournalManagerController::class, 'storeIssue'])->name('issues.store');
    Route::get('/issues/{id}', [JournalManagerController::class, 'showIssue'])->name('issues.show');
    Route::post('/issues/{id}/add-article', [JournalManagerController::class, 'addArticleToIssue'])->name('issues.add-article');
    Route::post('/issues/{id}/publish', [JournalManagerController::class, 'publishIssue'])->name('issues.publish');
    Route::post('/issues/{id}/set-current', [JournalManagerController::class, 'setCurrentIssue'])->name('issues.set-current');

    // 2. Pengguna, Tim Redaksi & Direktori Reviewer
    Route::get('/users', [JournalManagerController::class, 'users'])->name('users.index');
    Route::post('/users/assign-role', [JournalManagerController::class, 'assignRole'])->name('users.assign-role');
    Route::post('/users/reset-password', [JournalManagerController::class, 'resetPassword'])->name('users.reset-password');

    // 3. Bidang Naskah (Sections)
    Route::get('/sections', [JournalManagerController::class, 'sections'])->name('sections.index');
    Route::post('/sections', [JournalManagerController::class, 'storeSection'])->name('sections.store');
    Route::put('/sections/{id}', [JournalManagerController::class, 'updateSection'])->name('sections.update');
    Route::post('/sections/{id}/toggle-status', [JournalManagerController::class, 'toggleSectionStatus'])->name('sections.toggle-status');

    // 4. Pengaturan Jurnal & Kebijakan
    Route::get('/settings', [JournalManagerController::class, 'settings'])->name('settings.index');
    Route::post('/settings', [JournalManagerController::class, 'updateSettings'])->name('settings.update');
    Route::post('/settings/template', [JournalManagerController::class, 'uploadAuthorGuideline'])->name('settings.template.upload');
    Route::delete('/settings/template', [JournalManagerController::class, 'deleteAuthorGuideline'])->name('settings.template.destroy');
    Route::post('/settings/cover', [JournalManagerController::class, 'uploadCoverImage'])->name('settings.cover.upload');
    Route::delete('/settings/cover', [JournalManagerController::class, 'deleteCoverImage'])->name('settings.cover.destroy');

    // 5. Verifikasi & Pengelolaan Pembayaran APC Naskah
    Route::post('/submissions/{id}/payment/verify', [JournalManagerController::class, 'verifyPayment'])->name('submissions.payment.verify');
    Route::post('/submissions/{id}/payment/reject', [JournalManagerController::class, 'rejectPayment'])->name('submissions.payment.reject');
    Route::post('/submissions/{id}/payment/waive', [JournalManagerController::class, 'waivePayment'])->name('submissions.payment.waive');
    Route::get('/submissions/{id}/payment/proof', [JournalManagerController::class, 'downloadPaymentProof'])->name('submissions.payment.proof');
});

// Portal Proofreader (Verifikasi Bukti Baca Galai & Catatan Koreksi)
Route::middleware(['auth', 'role.access:proofreader'])->prefix('proofreader')->name('proofreader.')->group(function () {
    Route::get('/', function () {
        return redirect()->route('proofreader.submissions.index');
    })->name('dashboard');

    Route::get('/submissions', [ProofreaderSubmissionController::class, 'index'])->name('submissions.index');
    Route::get('/submissions/{id}', [ProofreaderSubmissionController::class, 'show'])->name('submissions.show');
    Route::get('/guidelines', [ProofreaderSubmissionController::class, 'guidelines'])->name('guidelines');

    Route::post('/add-note', [ProofreaderSubmissionController::class, 'addNote'])->name('add-note');
    Route::post('/verify-note', [ProofreaderSubmissionController::class, 'verifyNote'])->name('verify-note');
    Route::post('/complete', [ProofreaderSubmissionController::class, 'completeProofread'])->name('complete');
    Route::post('/escalate', [ProofreaderSubmissionController::class, 'submitEscalation'])->name('escalate');

    // Pengunduhan Berkas Galai PDF & Rujukan Copyediting
    Route::get('/galleys/{id}/download', [ProofreaderSubmissionController::class, 'downloadGalley'])->name('galleys.download');
    Route::get('/files/{id}/download', [ProofreaderSubmissionController::class, 'downloadFile'])->name('files.download');
});

// Portal System Administrator (Tata Kelola Multi-Jurnal, Pengguna Global & Platform)
Route::middleware(['auth', 'role.access:sysadmin'])->prefix('sysadmin')->name('sysadmin.')->group(function () {
    Route::get('/', function () {
        return redirect()->route('sysadmin.journals.index');
    })->name('dashboard');

    // 1. Manajemen Jurnal Ilmiah (Multi-Tenancy)
    Route::get('/journals', [SysAdminController::class, 'journals'])->name('journals.index');
    Route::post('/journals', [SysAdminController::class, 'storeJournal'])->name('journals.store');
    Route::post('/journals/{id}', [SysAdminController::class, 'updateJournal'])->name('journals.update');
    Route::post('/journals/{id}/status', [SysAdminController::class, 'updateJournalStatus'])->name('journals.update-status');

    // 2. Direktori Pengguna & Hak Akses Global
    Route::get('/users', [SysAdminController::class, 'users'])->name('users.index');
    Route::post('/users/assign-sysadmin', [SysAdminController::class, 'assignSysAdminRole'])->name('users.assign-sysadmin');
    Route::post('/users/revoke-sysadmin', [SysAdminController::class, 'revokeSysAdminRole'])->name('users.revoke-sysadmin');
    Route::post('/users/assign-journal-role', [SysAdminController::class, 'assignJournalRole'])->name('users.assign-journal-role');
    Route::post('/users/revoke-journal-role', [SysAdminController::class, 'revokeJournalRole'])->name('users.revoke-journal-role');
    Route::post('/users/reset-password', [SysAdminController::class, 'resetPassword'])->name('users.reset-password');
    Route::post('/users/import', [SysAdminController::class, 'importUsers'])->name('users.import');

    // 3. Pengaturan Platform & Kesehatan Server
    Route::get('/settings', [SysAdminController::class, 'settings'])->name('settings.index');
    Route::post('/settings', [SysAdminController::class, 'updateSettings'])->name('settings.update');
    Route::post('/settings/clear-cache', [SysAdminController::class, 'clearCache'])->name('settings.clear-cache');

    // 4. Jejak Audit & Pemantauan Sistem
    Route::get('/audit-logs', [SysAdminController::class, 'auditLogs'])->name('audit-logs.index');
});

Route::redirect('/submissions', '/author/submissions');
Route::get('/dashboard', function () {
    /** @var User|null $user */
    $user = Auth::user();

    // Redirect to the user's default portal route or fallback to author submissions
    return redirect()->route($user ? $user->defaultPortalRoute() : 'author.submissions.index');
})->middleware('auth')->name('dashboard');

// Portal Publik Multi-Tenancy per Instansi Jurnal (/{journalSlug})
Route::prefix('{journalSlug}')
    ->where(['journalSlug' => '^(?!author|eic|section-editor|reviewer|copyeditor|layouteditor|journalmanager|proofreader|sysadmin|login|register|logout|dashboard|password|email|oai|auth|account|articles|issues|archives|about|announcements|submissions|journals|cover$)[^/]+$'])
    ->name('journal.scoped.')->group(function () {
        Route::get('/', [PublicJournalController::class, 'index'])->name('index');
        Route::get('/cover', [PublicJournalController::class, 'showJournalCover'])->name('cover');
        Route::get('/articles/search', [PublicJournalController::class, 'search'])->name('articles.search');
        Route::get('/articles/{slugOrId}', [PublicJournalController::class, 'showArticle'])->name('articles.show');
        Route::get('/issues/current', [PublicJournalController::class, 'currentIssue'])->name('issues.current');
        Route::get('/issues/{id}', [PublicJournalController::class, 'showIssue'])->name('issues.show');
        Route::get('/archives', [PublicJournalController::class, 'archives'])->name('archives');
        Route::get('/journals', [PublicJournalController::class, 'journalsDirectory'])->name('journals.index');
        Route::get('/about', [PublicJournalController::class, 'about'])->name('about');
        Route::get('/about/editorial-team', [PublicJournalController::class, 'editorialTeam'])->name('about.editorial-team');
        Route::get('/about/policies', [PublicJournalController::class, 'policies'])->name('about.policies');
        Route::get('/about/submissions', [PublicJournalController::class, 'submissionsGuide'])->name('about.submissions');
        Route::get('/about/submissions/template', [PublicJournalController::class, 'downloadAuthorGuideline'])->name('about.submissions.template');
        Route::get('/about/contact', [PublicJournalController::class, 'contact'])->name('about.contact');
        Route::get('/announcements', [PublicJournalController::class, 'announcements'])->name('announcements.index');
        Route::get('/announcements/{id}', [PublicJournalController::class, 'showAnnouncement'])->name('announcements.show');
    });
