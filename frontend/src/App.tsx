import { useMemo, useState } from 'react';
import { createApiClient, type AdminApiClient } from './api/client';
import type {
  AuthUser,
  PriceRuleItem,
  TenantMembership,
  UpdatePriceRulePayload,
} from './api/types';
import { EventPicker } from './components/EventPicker';
import { InventoryTable } from './components/InventoryTable';
import { LoginForm } from './components/LoginForm';
import { PriceRuleForm } from './components/PriceRuleForm';
import { PriceRulesTable } from './components/PriceRulesTable';
import { useEventData } from './hooks/useEventData';

interface SessionState {
  token: string;
  user: AuthUser;
  tenants: TenantMembership[];
  activeTenantId: number;
}

export interface AppProps {
  apiClient?: AdminApiClient;
}

export function App({ apiClient }: AppProps) {
  const client = useMemo(() => apiClient ?? createApiClient(), [apiClient]);

  // Token lives strictly in React state (in-memory only, never persisted to storage).
  const [session, setSession] = useState<SessionState | null>(null);
  const [editingRule, setEditingRule] = useState<PriceRuleItem | null>(null);
  const [saveSuccess, setSaveSuccess] = useState<string | null>(null);

  const {
    events,
    eventsLoading,
    eventsError,
    selectedEventId,
    setSelectedEventId,
    ticketTypes,
    priceRules,
    setPriceRules,
    detailsLoading,
    detailsError,
  } = useEventData(client, session?.token ?? null, session?.activeTenantId ?? null);

  const activeTenant = useMemo(() => {
    if (!session) return null;
    return session.tenants.find((t) => t.id === session.activeTenantId) ?? null;
  }, [session]);

  const canEdit = activeTenant !== null && activeTenant.role !== 'viewer';

  const selectedEvent = useMemo(
    () => events.find((e) => e.id === selectedEventId) ?? null,
    [events, selectedEventId],
  );

  async function handleLogin(email: string, password: string) {
    const response = await client.login(email, password);
    const firstTenant = response.tenants[0];
    if (!firstTenant) {
      throw new Error('This account has no tenant memberships.');
    }

    setSession({
      token: response.token,
      user: response.user,
      tenants: response.tenants,
      activeTenantId: firstTenant.id,
    });
    setEditingRule(null);
    setSaveSuccess(null);
  }

  async function handleLogout() {
    if (!session) return;
    const token = session.token;
    setSession(null);
    setEditingRule(null);
    setSaveSuccess(null);

    try {
      await client.logout(token);
    } catch {
      // Token is already cleared from memory.
    }
  }

  async function handleSaveRule(ruleId: number, payload: UpdatePriceRulePayload) {
    if (!session || selectedEventId === null || !canEdit) {
      return;
    }

    const updated = await client.updatePriceRule(
      session.token,
      session.activeTenantId,
      selectedEventId,
      ruleId,
      payload,
    );

    setPriceRules((prev) => prev.map((rule) => (rule.id === updated.id ? updated : rule)));
    setEditingRule(null);
    setSaveSuccess(`Saved "${updated.name}".`);
  }

  if (!session) {
    return <LoginForm onLogin={handleLogin} />;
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

      <EventPicker
        tenants={session.tenants}
        activeTenantId={session.activeTenantId}
        onTenantChange={(tenantId) => {
          setSession((prev) => (prev ? { ...prev, activeTenantId: tenantId } : null));
          setEditingRule(null);
          setSaveSuccess(null);
        }}
        events={events}
        selectedEventId={selectedEventId}
        onEventChange={(eventId) => {
          setSelectedEventId(eventId);
          setEditingRule(null);
          setSaveSuccess(null);
        }}
        loading={eventsLoading}
        error={eventsError}
      />

      {selectedEvent && (
        <>
          {detailsError && (
            <div className="alert-error" role="alert">
              {detailsError}
            </div>
          )}

          <InventoryTable
            eventTitle={selectedEvent.title}
            ticketTypes={ticketTypes}
            loading={detailsLoading}
          />

          <section className="card" aria-labelledby="rules-heading">
            <h2 id="rules-heading">Price Rules</h2>

            {saveSuccess && (
              <div className="alert-success" role="status">
                {saveSuccess}
              </div>
            )}

            <PriceRulesTable
              currency={selectedEvent.currency}
              priceRules={priceRules}
              loading={detailsLoading}
              canEdit={canEdit}
              onEdit={(rule) => {
                setEditingRule(rule);
                setSaveSuccess(null);
              }}
            />

            {canEdit && editingRule && (
              <PriceRuleForm
                key={editingRule.id}
                rule={editingRule}
                onSave={handleSaveRule}
                onCancel={() => setEditingRule(null)}
              />
            )}
          </section>
        </>
      )}
    </main>
  );
}
