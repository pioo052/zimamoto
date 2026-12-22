<?php
declare(strict_types=1);

use Zimamoto\Controllers\AiController;
use Zimamoto\Controllers\AttemptController;
use Zimamoto\Controllers\AuthController;
use Zimamoto\Controllers\DashboardController;
use Zimamoto\Controllers\DocumentController;
use Zimamoto\Controllers\ExamController;
use Zimamoto\Controllers\ProfileController;
use Zimamoto\Controllers\SubjectController;
use Zimamoto\Http\Request;
use Zimamoto\Http\Response;
use Zimamoto\Http\Router;

return static function (array $config): Router {
    $router = new Router();

    $auth = new AuthController($config);
    $profile = new ProfileController($config);
    $subjects = new SubjectController($config);
    $documents = new DocumentController($config);
    $exams = new ExamController($config);
    $ai = new AiController($config);
    $attempts = new AttemptController($config);
    $dashboard = new DashboardController($config);

    $router->get('/api/health', static fn(Request $r, array $p) => Response::ok(['status' => 'ok', 'time' => gmdate('c')]));

    // Authentication
    $router->post('/api/auth/register', [$auth, 'register']);
    $router->post('/api/auth/login', [$auth, 'login']);
    $router->post('/api/auth/logout', [$auth, 'logout']);
    $router->get('/api/auth/me', [$auth, 'me']);

    // Profile
    $router->put('/api/profile', [$profile, 'update']);
    $router->post('/api/profile/password', [$profile, 'password']);

    // Subjects
    $router->get('/api/subjects', [$subjects, 'index']);
    $router->post('/api/subjects', [$subjects, 'store']);
    $router->get('/api/subjects/{id}', [$subjects, 'show']);
    $router->put('/api/subjects/{id}', [$subjects, 'update']);
    $router->delete('/api/subjects/{id}', [$subjects, 'destroy']);
    $router->post('/api/subjects/{id}/archive', [$subjects, 'archive']);
    $router->post('/api/subjects/{id}/restore', [$subjects, 'restore']);

    // Study documents
    $router->get('/api/documents', [$documents, 'index']);
    $router->post('/api/documents', [$documents, 'store']);
    $router->get('/api/documents/{id}', [$documents, 'show']);
    $router->delete('/api/documents/{id}', [$documents, 'destroy']);

    // AI + study notes
    $router->get('/api/ai/status', [$ai, 'status']);
    $router->post('/api/ai/exams', [$ai, 'generateExam']);
    $router->post('/api/ai/study-notes', [$ai, 'generateNotes']);
    $router->get('/api/study-notes', [$ai, 'notesIndex']);
    $router->delete('/api/study-notes/{id}', [$ai, 'notesDestroy']);

    // Examinations
    $router->get('/api/exams', [$exams, 'index']);
    $router->post('/api/exams', [$exams, 'store']);
    $router->get('/api/exams/{id}', [$exams, 'show']);
    $router->put('/api/exams/{id}', [$exams, 'update']);
    $router->delete('/api/exams/{id}', [$exams, 'destroy']);
    $router->delete('/api/exams/{id}/force', [$exams, 'forceDestroy']);
    $router->post('/api/exams/{id}/publish', [$exams, 'publish']);
    $router->post('/api/exams/{id}/unpublish', [$exams, 'unpublish']);
    $router->post('/api/exams/{id}/questions', [$exams, 'addQuestion']);
    $router->put('/api/exams/{id}/questions/{qid}', [$exams, 'updateQuestion']);
    $router->delete('/api/exams/{id}/questions/{qid}', [$exams, 'deleteQuestion']);
    $router->post('/api/exams/{id}/questions/{qid}/regenerate', [$exams, 'regenerateQuestion']);
    $router->post('/api/exams/{id}/regenerate', [$exams, 'regenerateExam']);
    $router->get('/api/exams/{id}/attempts', [$attempts, 'indexForExam']);

    // Attempts and results
    $router->post('/api/exams/{id}/attempts', [$attempts, 'start']);
    $router->get('/api/attempts/{id}', [$attempts, 'show']);
    $router->put('/api/attempts/{id}/answers/{qid}', [$attempts, 'saveAnswer']);
    $router->post('/api/attempts/{id}/submit', [$attempts, 'submit']);
    $router->get('/api/attempts/{id}/result', [$attempts, 'result']);

    // Dashboard and analytics
    $router->get('/api/dashboard', [$dashboard, 'show']);

    return $router;
};
