import type { EventSummary, TenantMembership } from '../api/types';

export interface EventPickerProps {
  tenants: TenantMembership[];
  activeTenantId: number;
  onTenantChange: (tenantId: number) => void;
  events: EventSummary[];
  selectedEventId: number | null;
  onEventChange: (eventId: number) => void;
  loading: boolean;
  error: string | null;
}

export function EventPicker({
  tenants,
  activeTenantId,
  onTenantChange,
  events,
  selectedEventId,
  onEventChange,
  loading,
  error,
}: EventPickerProps) {
  return (
    <section className="card" aria-label="Event selection">
      <div className="controls-row">
        {tenants.length > 1 && (
          <div className="field">
            <label htmlFor="tenant-select">Tenant</label>
            <select
              id="tenant-select"
              value={activeTenantId}
              onChange={(e) => onTenantChange(Number(e.target.value))}
            >
              {tenants.map((tenant) => (
                <option key={tenant.id} value={tenant.id}>
                  {tenant.name} ({tenant.role})
                </option>
              ))}
            </select>
          </div>
        )}

        <div className="field">
          <label htmlFor="event-select">Event</label>
          {loading ? (
            <p className="muted">Loading events...</p>
          ) : events.length === 0 ? (
            <p className="muted">No events found for this tenant.</p>
          ) : (
            <select
              id="event-select"
              value={selectedEventId ?? ''}
              onChange={(e) => onEventChange(Number(e.target.value))}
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

      {error && (
        <div className="alert-error" role="alert" style={{ marginTop: 12, marginBottom: 0 }}>
          {error}
        </div>
      )}
    </section>
  );
}
