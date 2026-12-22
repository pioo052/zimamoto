<?php
declare(strict_types=1);

namespace Zimamoto\Controllers;

use Zimamoto\ExamRepository;
use Zimamoto\Http\Request;
use Zimamoto\Http\Response;
use Zimamoto\Present;
use Zimamoto\Services\PerformanceAnalysisService;

final class DashboardController extends Controller
{
    public function show(Request $r): never
    {
        $user = $this->user($r);
        $uid = (int) $user['id'];

        $counts = [
            'subjects' => (int) $this->scalar('SELECT COUNT(*) FROM subjects WHERE user_id = ? AND archived_at IS NULL', [$uid]),
            'documents' => (int) $this->scalar('SELECT COUNT(*) FROM documents WHERE user_id = ?', [$uid]),
            'exams' => (int) $this->scalar('SELECT COUNT(*) FROM exams WHERE user_id = ?', [$uid]),
            'publishedExams' => (int) $this->scalar("SELECT COUNT(*) FROM exams WHERE user_id = ? AND status = 'published'", [$uid]),
            'draftExams' => (int) $this->scalar("SELECT COUNT(*) FROM exams WHERE user_id = ? AND status = 'draft'", [$uid]),
            'completedAttempts' => (int) $this->scalar("SELECT COUNT(*) FROM exam_attempts WHERE user_id = ? AND status = 'submitted'", [$uid]),
            'studyNotes' => (int) $this->scalar('SELECT COUNT(*) FROM study_notes WHERE user_id = ?', [$uid]),
        ];
        $avgRaw = $this->scalar("SELECT AVG(percentage) FROM exam_attempts WHERE user_id = ? AND status = 'submitted'", [$uid]);
        $average = $avgRaw !== false && $avgRaw !== null ? round((float) $avgRaw, 1) : null;

        $stmt = $this->pdo->prepare(
            'SELECT a.*, e.title AS exam_title, s.name AS subject_name
             FROM exam_attempts a JOIN exams e ON e.id = a.exam_id LEFT JOIN subjects s ON s.id = e.subject_id
             WHERE a.user_id = ? AND a.status = \'submitted\' ORDER BY a.submitted_at DESC, a.id DESC LIMIT 5'
        );
        $stmt->execute([$uid]);
        $recentResults = array_map(static fn($row) => Present::attempt($row), $stmt->fetchAll());

        $stmt = $this->pdo->prepare(ExamRepository::SELECT . " WHERE e.user_id = ? ORDER BY e.updated_at DESC, e.id DESC LIMIT 5");
        $stmt->execute([$uid]);
        $recentExams = array_map(static fn($row) => Present::exam($row), $stmt->fetchAll());

        $stmt = $this->pdo->prepare(
            "SELECT e.subject_id AS subjectId, COALESCE(s.name, 'General') AS subjectName, COUNT(*) AS attempts, AVG(a.percentage) AS averagePercentage
             FROM exam_attempts a JOIN exams e ON e.id = a.exam_id LEFT JOIN subjects s ON s.id = e.subject_id
             WHERE a.user_id = ? AND a.status = 'submitted' GROUP BY e.subject_id, s.name ORDER BY averagePercentage ASC"
        );
        $stmt->execute([$uid]);
        $subjectPerformance = [];
        foreach ($stmt->fetchAll() as $row) {
            $subjectPerformance[] = [
                'subjectId' => $row['subjectId'] !== null ? (int) $row['subjectId'] : 0,
                'subjectName' => (string) $row['subjectName'],
                'attempts' => (int) $row['attempts'],
                'averagePercentage' => round((float) $row['averagePercentage'], 1),
            ];
        }

        $stmt = $this->pdo->prepare(
            "SELECT q.question_text AS questionText, s.name AS subjectName, COUNT(*) AS missCount
             FROM attempt_answers aa
             JOIN exam_attempts a ON a.id = aa.attempt_id
             JOIN exam_questions q ON q.id = aa.question_id
             JOIN exams e ON e.id = a.exam_id
             LEFT JOIN subjects s ON s.id = e.subject_id
             WHERE a.user_id = ? AND a.status = 'submitted' AND aa.is_correct = 0 AND aa.user_answer IS NOT NULL AND TRIM(aa.user_answer) != ''
             GROUP BY q.id ORDER BY missCount DESC, q.id ASC LIMIT 5"
        );
        $stmt->execute([$uid]);
        $frequentlyMissed = [];
        foreach ($stmt->fetchAll() as $row) {
            $frequentlyMissed[] = [
                'questionText' => (string) $row['questionText'],
                'subjectName' => $row['subjectName'] !== null ? (string) $row['subjectName'] : null,
                'missCount' => (int) $row['missCount'],
            ];
        }

        $stmt = $this->pdo->prepare('SELECT * FROM activities WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 10');
        $stmt->execute([$uid]);
        $activities = array_map(static fn($row) => Present::activity($row), $stmt->fetchAll());

        Response::ok([
            'counts' => $counts,
            'averagePercentage' => $average,
            'recentResults' => $recentResults,
            'recentExams' => $recentExams,
            'subjectPerformance' => $subjectPerformance,
            'frequentlyMissed' => $frequentlyMissed,
            'analytics' => PerformanceAnalysisService::overview($subjectPerformance, $frequentlyMissed, $counts['completedAttempts'], $average),
            'activities' => $activities,
        ]);
    }
}
