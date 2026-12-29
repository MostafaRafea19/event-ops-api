import { useEffect, useState } from 'react';
import type { AdminApiClient } from '../api/client';
import type { EventSummary, PriceRuleItem, TicketTypeItem } from '../api/types';

export interface EventDataState {
  events: EventSummary[];
  eventsLoading: boolean;
  eventsError: string | null;
  selectedEventId: number | null;
  setSelectedEventId: (eventId: number) => void;
  ticketTypes: TicketTypeItem[];
  priceRules: PriceRuleItem[];
  setPriceRules: React.Dispatch<React.SetStateAction<PriceRuleItem[]>>;
  detailsLoading: boolean;
  detailsError: string | null;
}

export function useEventData(
  client: AdminApiClient,
  token: string | null,
  tenantId: number | null,
): EventDataState {
  const [events, setEvents] = useState<EventSummary[]>([]);
  const [eventsLoading, setEventsLoading] = useState(false);
  const [eventsError, setEventsError] = useState<string | null>(null);
  const [selectedEventId, setSelectedEventId] = useState<number | null>(null);

  const [ticketTypes, setTicketTypes] = useState<TicketTypeItem[]>([]);
  const [priceRules, setPriceRules] = useState<PriceRuleItem[]>([]);
  const [detailsLoading, setDetailsLoading] = useState(false);
  const [detailsError, setDetailsError] = useState<string | null>(null);

  useEffect(() => {
    if (!token || tenantId === null) {
      setEvents([]);
      setSelectedEventId(null);
      setEventsError(null);
      return;
    }

    let cancelled = false;
    setEventsLoading(true);
    setEventsError(null);
    setEvents([]);
    setSelectedEventId(null);

    client
      .listEvents(token, tenantId)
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
  }, [client, token, tenantId]);

  useEffect(() => {
    if (!token || tenantId === null || selectedEventId === null) {
      setTicketTypes([]);
      setPriceRules([]);
      setDetailsError(null);
      return;
    }

    let cancelled = false;
    setDetailsLoading(true);
    setDetailsError(null);

    Promise.all([
      client.listTicketTypes(token, tenantId, selectedEventId),
      client.listPriceRules(token, tenantId, selectedEventId),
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
  }, [client, token, tenantId, selectedEventId]);

  return {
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
  };
}
