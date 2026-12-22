import { Link } from 'react-router-dom';
import { Compass } from 'lucide-react';
import { EmptyState } from '../components/ui';

export function NotFoundPage() {
  return (
    <div className="card">
      <EmptyState
        icon={Compass}
        title="Page not found"
        description="The page you are looking for does not exist, or the link is incorrect."
        action={<Link to="/" className="btn btn-primary btn-md">Go to dashboard</Link>}
      />
    </div>
  );
}
