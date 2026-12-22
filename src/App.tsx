import { Route, Routes } from 'react-router-dom';
import { Layout } from './components/Layout';
import { GuestOnly, ProtectedRoute } from './components/ProtectedRoute';
import { DashboardPage } from './pages/Dashboard';
import { ExamDraftPage } from './pages/ExamDraft';
import { ExamsPage } from './pages/Exams';
import { GeneratePage } from './pages/GenerateExam';
import { LoginPage } from './pages/Login';
import { NotFoundPage } from './pages/NotFound';
import { NotesPage } from './pages/Notes';
import { ProfilePage } from './pages/Profile';
import { RegisterPage } from './pages/Register';
import { ResultsPage } from './pages/Results';
import { SubjectDetailPage } from './pages/SubjectDetail';
import { SubjectsPage } from './pages/Subjects';
import { TakeExamPage } from './pages/TakeExam';
import { UploadPage } from './pages/UploadNotes';

export default function App() {
  return (
    <Routes>
      <Route path="/login" element={<GuestOnly><LoginPage /></GuestOnly>} />
      <Route path="/register" element={<GuestOnly><RegisterPage /></GuestOnly>} />
      <Route element={<ProtectedRoute><Layout /></ProtectedRoute>}>
        <Route path="/" element={<DashboardPage />} />
        <Route path="/subjects" element={<SubjectsPage />} />
        <Route path="/subjects/:id" element={<SubjectDetailPage />} />
        <Route path="/upload" element={<UploadPage />} />
        <Route path="/generate" element={<GeneratePage />} />
        <Route path="/exams" element={<ExamsPage />} />
        <Route path="/exams/:id/edit" element={<ExamDraftPage />} />
        <Route path="/exams/:examId/take" element={<TakeExamPage />} />
        <Route path="/results/:attemptId" element={<ResultsPage />} />
        <Route path="/notes" element={<NotesPage />} />
        <Route path="/profile" element={<ProfilePage />} />
        <Route path="*" element={<NotFoundPage />} />
      </Route>
    </Routes>
  );
}
