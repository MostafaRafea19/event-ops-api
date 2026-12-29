import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { ApiError, createApiClient, type AdminApiClient } from './api/client';
import type {
  AuthUser,
  EventSummary,
  PriceRuleItem,
  TenantMembership,
  TicketTypeItem,
  UpdatePriceRulePayload,
} from './api/types';

interface SessionState {
  token: string;
  user: AuthUser;
  tenants: TenantMembership[];
  activeTenantId: number;
}

interface EditRuleFormState {
  id: number;
  type: PriceRuleItem['type'];
  name: string;
  code: string;
  overridePriceMinor: string;
  discountPercent: string;
  startsAt: string;
  endsAt: string;
  isActive: boolean;
}

function formatMoney(minor: number, currency: string): string {
  return `${currency} ${(minor / 100).toFixed(2)}`;
}

function toEditForm(rule: PriceRuleItem): EditRuleFormState {
  return {
    id: rule.id,
    type: rule.type,
    name: rule.name,
    code: rule.code ?? '',
    overridePriceMinor: rule.override_price_minor !== null ? String(rule.override_price_minor) : '',
    discountPercent: rule.discount_percent !== null ? String(rule.discount_percent) : '',
    startsAt: rule.starts_at ?? '',
    endsAt: rule.ends_at ?? '',
    isActive: rule.is_active,
  };
}

export interface AppProps {
  apiClient?: AdminApiClient;
}

export function App({ apiClient }: AppProps) {
  const client = useMemo(() => apiClient ?? createApiClient(), [apiClient]);

  // Token lives strictly in React state (in-memory only, never persisted to storage).
  const [session, setSession] = useState<SessionState | null>(null);

  // Login form state
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [loginLoading, setLoginLoading] = useState(false);
  const [loginError, setLoginError] = useState<string | null>(null);
  const [loginFieldErrors, setLoginFieldErrors] = useState<Record<string, string[]>>({});

  // Events state
  const [events, setEvents] = useState<EventSummary[]>([]);
  const [eventsLoading, setEventsLoading] = useState(false);
  const [eventsError, setEventsError] = useState<string | null>(null);
  const [selectedEventId, setSelectedEventId] = useState<number | null>(null);

  // Selected event details
  const [ticketTypes, setTicketTypes] = useState<TicketTypeItem[]>([]);
  const [priceRules, setPriceRules] = useState<PriceRuleItem[]>([]);
  const [detailsLoading, setDetailsLoading] = useState(false);
  const [detailsError, setDetailsError] = useState<string | null>(null);

  // Edit price rule state
  const [editingRule, setEditingRule] = useState<EditRuleFormState | null>(null);
  const [saveLoading, setSaveLoading] = useState(false);
  const [saveError, setSaveError] = useState<string | null>(null);
  const [saveFieldErrors, setSaveFieldErrors] = useState<Record<string, string[]>>({});
  const [saveSuccess, setSaveSuccess] = useState<string | null>(null);

  const activeTenant = useMemo(() => {
    if (!session) return null;
    return session.tenants.find((t) => t.id === session.activeTenantId) ?? null;
  }, [session]);

  const canEdit = activeTenant !== null && activeTenant.role !== 'viewer';

  const selectedEvent = useMemo(
    () => events.find((e) => e.id === selectedEventId) ?? null,
    [events, selectedEventId],
  );

  // Load events whenever session or active tenant changes.
  useEffect(() => {
    if (!session) {
      return;
    }

    let cancelled = false;
    setEventsLoading(true);
    setEventsError(null);
    setEvents([]);
    setSelectedEventId(null);
    setEditingRule(null);

    client
      .listEvents(session.token, session.activeTenantId)
      .then((loadedEvents) => {
        if (cancelled) return;
        setEvents(loadedEvents);
        setSelectedEventId(loadedEvents[0]?.id ?? null);
      })
      .catch((err: unknown) => {
        if (cancelled) return;
        setEventsError(err instanceof Error ? err.message : 'Failed to load events.');
      })
      .finally(() => {
        if (!cancelled) {
          setEventsLoading(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [client, session]);

  // Load ticket types & price rules whenever selected event changes.
  useEffect(() => {
    if (!session || selectedEventId === null) {
      setTicketTypes([]);
      setPriceRules([]);
      return;
    }

    let cancelled = false;
    setDetailsLoading(true);
    setDetailsError(null);
    setEditingRule(null);
    setSaveError(null);
    setSaveFieldErrors({});
    setSaveSuccess(null);

    Promise.all([
      client.listTicketTypes(session.token, session.activeTenantId, selectedEventId),
      client.listPriceRules(session.token, session.activeTenantId, selectedEventId),
    ])
      .then(([loadedTypes, loadedRules]) => {
        if (cancelled) return;
        setTicketTypes(loadedTypes);
        setPriceRules(loadedRules);
      })
      .catch((err: unknown) => {
        if (cancelled) return;
        setDetailsError(err instanceof Error ? err.message : 'Failed to load event details.');
      })
      .finally(() => {
        if (!cancelled) {
          setDetailsLoading(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [client, session, selectedEventId]);

  async function handleLogin(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    setLoginLoading(true);
    setLoginError(null);
    setLoginFieldErrors({});

    try {
      const response = await client.login(email.trim(), password);
      const firstTenant = response.tenants[0];
      if (!firstTenant) {
        setLoginError('This account has no tenant memberships.');
        return;
      }

      setSession({
        token: response.token,
        user: response.user,
        tenants: response.tenants,
        activeTenantId: firstTenant.id,
      });
      setPassword('');
    } catch (err: unknown) {
      if (err instanceof ApiError) {
        setLoginError(err.detail);
        setLoginFieldErrors(err.fieldErrors);
      } else {
        setLoginError('Unable to sign in.');
      }
    } finally {
      setLoginLoading(false);
    }
  }

  async function handleLogout() {
    if (!session) return;
    const token = session.token;
    setSession(null);
    setEvents([]);
    setSelectedEventId(null);
    setTicketTypes([]);
    setPriceRules([]);
    setEditingRule(null);

    try {
      await client.logout(token);
    } catch {
      // Token is already cleared from memory.
    }
  }

  async function handleSaveRule(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    if (!session || selectedEventId === null || !editingRule || !canEdit) {
      return;
    }

    setSaveLoading(true);
    setSaveError(null);
    setSaveFieldErrors({});
    setSaveSuccess(null);

    const payload: UpdatePriceRulePayload = {
      name: editingRule.name.trim(),
      is_active: editingRule.isActive,
      starts_at: editingRule.startsAt.trim() !== '' ? editingRule.startsAt.trim() : null,
      ends_at: editingRule.endsAt.trim() !== '' ? editingRule.endsAt.trim() : null,
    };

    if (editingRule.type === 'early_bird') {
      payload.override_price_minor =
        editingRule.overridePriceMinor.trim() !== ''
          ? Number(editingRule.overridePriceMinor)
          : null;
    } else {
      payload.code = editingRule.code.trim() !== '' ? editingRule.code.trim() : null;
      payload.discount_percent =
        editingRule.discountPercent.trim() !== '' ? Number(editingRule.discountPercent) : null;
    }

    try {
      const updated = await client.updatePriceRule(
        session.token,
        session.activeTenantId,
        selectedEventId,
        editingRule.id,
        payload,
      );
      setPriceRules((prev) => prev.map((rule) => (rule.id === updated.id ? updated : rule)));
      setEditingRule(null);
      setSaveSuccess(`Saved "${updated.name}".`);
    } catch (err: unknown) {
      if (err instanceof ApiError) {
        setSaveError(err.detail);
        setSaveFieldErrors(err.fieldErrors);
      } else {
        setSaveError('Failed to save price rule.');
      }
    } finally {
      setSaveLoading(false);
    }
  }

  if (!session) {
    return (
      <main className="page">
        <section className="card login-card" aria-labelledby="login-heading">
          <h1 id="login-heading">Event Ops Admin</h1>
          <p className="muted" style={{ marginBottom: 16 }}>
            Sign in with your organizer account to inspect ticket inventory and manage price rules.
          </p>

          {loginError && (
            <div className="alert-error" role="alert">
              {loginError}
            </div>
          )}

          <form onSubmit={handleLogin} noValidate>
            <div className="field">
              <label htmlFor="login-email">Email</label>
              <input
                id="login-email"
                type="email"
                autoComplete="username"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                aria-invalid={Boolean(loginFieldErrors.email?.length)}
                aria-describedby={loginFieldErrors.email?.length ? 'login-email-error' : undefined}
                required
              />
              {loginFieldErrors.email?.[0] && (
                <p id="login-email-error" className="field-error" role="alert">
                  {loginFieldErrors.email[0]}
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
                aria-invalid={Boolean(loginFieldErrors.password?.length)}
                aria-describedby={
                  loginFieldErrors.password?.length ? 'login-password-error' : undefined
                }
                required
              />
              {loginFieldErrors.password?.[0] && (
                <p id="login-password-error" className="field-error" role="alert">
                  {loginFieldErrors.password[0]}
                </p>
              )}
            </div>

            <button className="btn btn-primary" type="submit" disabled={loginLoading}>
              {loginLoading ? 'Signing in...' : 'Sign in'}
            </button>
          </form>
        </section>
      </main>
    );
  }

  return (
    <main className="page">
      <header className="topbar">
        <h1>Event Ops Admin</h1>
        <div className="topbar-meta">
          <span>{session.user.name}</span>
          {activeTenant && (
            <>
              <span>· {activeTenant.name}</span>
              <span className="badge badge-role">{activeTenant.role}</span>
            </>
          )}
          <button type="button" className="btn" onClick={handleLogout}>
            Sign out
          </button>
        </div>
      </header>

      <section className="card" aria-label="Event selection">
        <div className="controls-row">
          {session.tenants.length > 1 && (
            <div className="field">
              <label htmlFor="tenant-select">Tenant</label>
              <select
                id="tenant-select"
                value={session.activeTenantId}
                onChange={(e) =>
                  setSession((prev) =>
                    prev ? { ...prev, activeTenantId: Number(e.target.value) } : null,
                  )
                }
              >
                {session.tenants.map((tenant) => (
                  <option key={tenant.id} value={tenant.id}>
                    {tenant.name} ({tenant.role})
                  </option>
                ))}
              </select>
            </div>
          )}

          <div className="field">
            <label htmlFor="event-select">Event</label>
            {eventsLoading ? (
              <p className="muted">Loading events...</p>
            ) : events.length === 0 ? (
              <p className="muted">No events found for this tenant.</p>
            ) : (
              <select
                id="event-select"
                value={selectedEventId ?? ''}
                onChange={(e) => setSelectedEventId(Number(e.target.value))}
              >
                {events.map((ev) => (
                  <option key={ev.id} value={ev.id}>
                    {ev.title} ({ev.status})
                  </option>
                ))}
              </select>
            )}
          </div>
        </div>

        {eventsError && (
          <div className="alert-error" role="alert" style={{ marginTop: 12, marginBottom: 0 }}>
            {eventsError}
          </div>
        )}
      </section>

      {selectedEvent && (
        <>
          {detailsError && (
            <div className="alert-error" role="alert">
              {detailsError}
            </div>
          )}

          <section className="card" aria-labelledby="inventory-heading">
            <h2 id="inventory-heading">Ticket Inventory — {selectedEvent.title}</h2>
            {detailsLoading ? (
              <p className="muted">Loading inventory...</p>
            ) : ticketTypes.length === 0 ? (
              <p className="muted">No ticket types configured for this event.</p>
            ) : (
              <table className="table">
                <thead>
                  <tr>
                    <th>Ticket Type</th>
                    <th className="num">Base Price</th>
                    <th className="num">Capacity</th>
                    <th className="num">Held</th>
                    <th className="num">Sold</th>
                    <th className="num">Available</th>
                  </tr>
                </thead>
                <tbody>
                  {ticketTypes.map((tt) => (
                    <tr key={tt.id}>
                      <td>{tt.name}</td>
                      <td className="num">{formatMoney(tt.base_price_minor, tt.currency)}</td>
                      <td className="num">{tt.capacity}</td>
                      <td className="num">{tt.held_quantity}</td>
                      <td className="num">{tt.sold_quantity}</td>
                      <td className="num">{tt.available_quantity}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </section>

          <section className="card" aria-labelledby="rules-heading">
            <h2 id="rules-heading">Price Rules</h2>

            {saveSuccess && (
              <div className="alert-success" role="status">
                {saveSuccess}
              </div>
            )}

            {detailsLoading ? (
              <p className="muted">Loading price rules...</p>
            ) : priceRules.length === 0 ? (
              <p className="muted">No price rules configured for this event.</p>
            ) : (
              <table className="table">
                <thead>
                  <tr>
                    <th>Name</th>
                    <th>Type</th>
                    <th>Value</th>
                    <th>Status</th>
                    {canEdit && <th>Actions</th>}
                  </tr>
                </thead>
                <tbody>
                  {priceRules.map((rule) => (
                    <tr key={rule.id}>
                      <td>{rule.name}</td>
                      <td>{rule.type === 'early_bird' ? 'Early bird' : 'Promo code'}</td>
                      <td>
                        {rule.type === 'early_bird' && rule.override_price_minor !== null
                          ? formatMoney(rule.override_price_minor, selectedEvent.currency)
                          : `${rule.code ?? ''} (${rule.discount_percent ?? 0}% off)`}
                      </td>
                      <td>
                        <span
                          className={`badge ${rule.is_active ? 'badge-active' : 'badge-inactive'}`}
                        >
                          {rule.is_active ? 'Active' : 'Inactive'}
                        </span>
                      </td>
                      {canEdit && (
                        <td>
                          <button
                            type="button"
                            className="btn"
                            onClick={() => {
                              setEditingRule(toEditForm(rule));
                              setSaveError(null);
                              setSaveFieldErrors({});
                              setSaveSuccess(null);
                            }}
                          >
                            Edit
                          </button>
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            )}

            {canEdit && editingRule && (
              <form
                onSubmit={handleSaveRule}
                noValidate
                style={{ marginTop: 20, paddingTop: 16, borderTop: '1px solid #e2e8f0' }}
                aria-labelledby="edit-rule-heading"
              >
                <h3 id="edit-rule-heading" style={{ margin: '0 0 12px', fontSize: '1rem' }}>
                  Edit Price Rule
                </h3>

                {saveError && (
                  <div className="alert-error" role="alert">
                    {saveError}
                  </div>
                )}

                <div className="form-grid">
                  <div className="field">
                    <label htmlFor="rule-name">Rule Name</label>
                    <input
                      id="rule-name"
                      type="text"
                      value={editingRule.name}
                      onChange={(e) =>
                        setEditingRule((prev) => (prev ? { ...prev, name: e.target.value } : null))
                      }
                      aria-invalid={Boolean(saveFieldErrors.name?.length)}
                      aria-describedby={saveFieldErrors.name?.length ? 'rule-name-error' : undefined}
                    />
                    {saveFieldErrors.name?.[0] && (
                      <p id="rule-name-error" className="field-error" role="alert">
                        {saveFieldErrors.name[0]}
                      </p>
                    )}
                  </div>

                  {editingRule.type === 'early_bird' ? (
                    <div className="field">
                      <label htmlFor="rule-override-price">Override Price (minor units)</label>
                      <input
                        id="rule-override-price"
                        type="number"
                        value={editingRule.overridePriceMinor}
                        onChange={(e) =>
                          setEditingRule((prev) =>
                            prev ? { ...prev, overridePriceMinor: e.target.value } : null,
                          )
                        }
                        aria-invalid={Boolean(saveFieldErrors.override_price_minor?.length)}
                        aria-describedby={
                          saveFieldErrors.override_price_minor?.length
                            ? 'rule-override-price-error'
                            : undefined
                        }
                      />
                      {saveFieldErrors.override_price_minor?.[0] && (
                        <p id="rule-override-price-error" className="field-error" role="alert">
                          {saveFieldErrors.override_price_minor[0]}
                        </p>
                      )}
                    </div>
                  ) : (
                    <>
                      <div className="field">
                        <label htmlFor="rule-code">Promo Code</label>
                        <input
                          id="rule-code"
                          type="text"
                          value={editingRule.code}
                          onChange={(e) =>
                            setEditingRule((prev) =>
                              prev ? { ...prev, code: e.target.value } : null,
                            )
                          }
                          aria-invalid={Boolean(saveFieldErrors.code?.length)}
                          aria-describedby={
                            saveFieldErrors.code?.length ? 'rule-code-error' : undefined
                          }
                        />
                        {saveFieldErrors.code?.[0] && (
                          <p id="rule-code-error" className="field-error" role="alert">
                            {saveFieldErrors.code[0]}
                          </p>
                        )}
                      </div>

                      <div className="field">
                        <label htmlFor="rule-discount-percent">Discount Percent (1-100)</label>
                        <input
                          id="rule-discount-percent"
                          type="number"
                          value={editingRule.discountPercent}
                          onChange={(e) =>
                            setEditingRule((prev) =>
                              prev ? { ...prev, discountPercent: e.target.value } : null,
                            )
                          }
                          aria-invalid={Boolean(saveFieldErrors.discount_percent?.length)}
                          aria-describedby={
                            saveFieldErrors.discount_percent?.length
                              ? 'rule-discount-percent-error'
                              : undefined
                          }
                        />
                        {saveFieldErrors.discount_percent?.[0] && (
                          <p id="rule-discount-percent-error" className="field-error" role="alert">
                            {saveFieldErrors.discount_percent[0]}
                          </p>
                        )}
                      </div>
                    </>
                  )}

                  <div className="field">
                    <label htmlFor="rule-starts-at">Starts At (ISO UTC)</label>
                    <input
                      id="rule-starts-at"
                      type="text"
                      value={editingRule.startsAt}
                      onChange={(e) =>
                        setEditingRule((prev) =>
                          prev ? { ...prev, startsAt: e.target.value } : null,
                        )
                      }
                      aria-invalid={Boolean(saveFieldErrors.starts_at?.length)}
                      aria-describedby={
                        saveFieldErrors.starts_at?.length ? 'rule-starts-at-error' : undefined
                      }
                    />
                    {saveFieldErrors.starts_at?.[0] && (
                      <p id="rule-starts-at-error" className="field-error" role="alert">
                        {saveFieldErrors.starts_at[0]}
                      </p>
                    )}
                  </div>

                  <div className="field">
                    <label htmlFor="rule-ends-at">Ends At (ISO UTC)</label>
                    <input
                      id="rule-ends-at"
                      type="text"
                      value={editingRule.endsAt}
                      onChange={(e) =>
                        setEditingRule((prev) =>
                          prev ? { ...prev, endsAt: e.target.value } : null,
                        )
                      }
                      aria-invalid={Boolean(saveFieldErrors.ends_at?.length)}
                      aria-describedby={
                        saveFieldErrors.ends_at?.length ? 'rule-ends-at-error' : undefined
                      }
                    />
                    {saveFieldErrors.ends_at?.[0] && (
                      <p id="rule-ends-at-error" className="field-error" role="alert">
                        {saveFieldErrors.ends_at[0]}
                      </p>
                    )}
                  </div>
                </div>

                <div className="field field-checkbox">
                  <input
                    id="rule-active"
                    type="checkbox"
                    checked={editingRule.isActive}
                    onChange={(e) =>
                      setEditingRule((prev) =>
                        prev ? { ...prev, isActive: e.target.checked } : null,
                      )
                    }
                  />
                  <label htmlFor="rule-active">Rule is active</label>
                </div>

                <div className="btn-row">
                  <button type="submit" className="btn btn-primary" disabled={saveLoading}>
                    {saveLoading ? 'Saving...' : 'Save changes'}
                  </button>
                  <button
                    type="button"
                    className="btn"
                    onClick={() => {
                      setEditingRule(null);
                      setSaveError(null);
                      setSaveFieldErrors({});
                    }}
                  >
                    Cancel
                  </button>
                </div>
              </form>
            )}
          </section>
        </>
      )}
    </main>
  );
}
