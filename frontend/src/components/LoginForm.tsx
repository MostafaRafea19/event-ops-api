import { useState, type FormEvent } from 'react';
import { ApiError } from '../api/client';

export interface LoginFormProps {
  onLogin: (email: string, password: string) => Promise<void>;
}

export function LoginForm({ onLogin }: LoginFormProps) {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});

  async function handleSubmit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    setLoading(true);
    setError(null);
    setFieldErrors({});

    try {
      await onLogin(email.trim(), password);
      setPassword('');
    } catch (err: unknown) {
      if (err instanceof ApiError) {
        setError(err.detail);
        setFieldErrors(err.fieldErrors);
      } else if (err instanceof Error) {
        setError(err.message);
      } else {
        setError('Unable to sign in.');
      }
    } finally {
      setLoading(false);
    }
  }

  return (
    <main className="page">
      <section className="card login-card" aria-labelledby="login-heading">
        <h1 id="login-heading">Event Ops Admin</h1>
        <p className="muted" style={{ marginBottom: 16 }}>
          Sign in with your organizer account to inspect ticket inventory and manage price rules.
        </p>

        {error && (
          <div className="alert-error" role="alert">
            {error}
          </div>
        )}

        <form onSubmit={handleSubmit} noValidate>
          <div className="field">
            <label htmlFor="login-email">Email</label>
            <input
              id="login-email"
              type="email"
              autoComplete="username"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              aria-invalid={Boolean(fieldErrors.email?.length)}
              aria-describedby={fieldErrors.email?.length ? 'login-email-error' : undefined}
              required
            />
            {fieldErrors.email?.[0] && (
              <p id="login-email-error" className="field-error" role="alert">
                {fieldErrors.email[0]}
              </p>
            )}
          </div>

          <div className="field">
            <label htmlFor="login-password">Password</label>
            <input
              id="login-password"
              type="password"
              autoComplete="current-password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              aria-invalid={Boolean(fieldErrors.password?.length)}
              aria-describedby={fieldErrors.password?.length ? 'login-password-error' : undefined}
              required
            />
            {fieldErrors.password?.[0] && (
              <p id="login-password-error" className="field-error" role="alert">
                {fieldErrors.password[0]}
              </p>
            )}
          </div>

          <button className="btn btn-primary" type="submit" disabled={loading}>
            {loading ? 'Signing in...' : 'Sign in'}
          </button>
        </form>
      </section>
    </main>
  );
}
