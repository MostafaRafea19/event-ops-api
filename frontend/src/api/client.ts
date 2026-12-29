import type {
  EventSummary,
  LoginResponse,
  PriceRuleItem,
  ProblemDetailsPayload,
  TicketTypeItem,
  UpdatePriceRulePayload,
} from './types';

export class ApiError extends Error {
  readonly status: number;
  readonly title: string;
  readonly detail: string;
  readonly fieldErrors: Record<string, string[]>;

  constructor(
    status: number,
    title: string,
    detail: string,
    fieldErrors: Record<string, string[]> = {},
  ) {
    super(detail || title);
    this.name = 'ApiError';
    this.status = status;
    this.title = title;
    this.detail = detail;
    this.fieldErrors = fieldErrors;
  }
}

export interface AdminApiClient {
  login(email: string, password: string): Promise<LoginResponse>;
  logout(token: string): Promise<void>;
  listEvents(token: string, tenantId: number): Promise<EventSummary[]>;
  listTicketTypes(token: string, tenantId: number, eventId: number): Promise<TicketTypeItem[]>;
  listPriceRules(token: string, tenantId: number, eventId: number): Promise<PriceRuleItem[]>;
  updatePriceRule(
    token: string,
    tenantId: number,
    eventId: number,
    priceRuleId: number,
    payload: UpdatePriceRulePayload,
  ): Promise<PriceRuleItem>;
}

async function requestJson<T>(
  path: string,
  init: RequestInit = {},
): Promise<T> {
  const response = await fetch(path, {
    ...init,
    headers: {
      Accept: 'application/json',
      ...(init.body !== undefined ? { 'Content-Type': 'application/json' } : {}),
      ...init.headers,
    },
  });

  if (response.status === 204) {
    return undefined as T;
  }

  let parsed: unknown = null;
  const text = await response.text();
  if (text !== '') {
    try {
      parsed = JSON.parse(text);
    } catch {
      parsed = null;
    }
  }

  if (!response.ok) {
    const problem = (parsed && typeof parsed === 'object' ? parsed : {}) as ProblemDetailsPayload;
    throw new ApiError(
      response.status,
      problem.title ?? response.statusText ?? 'Request failed',
      problem.detail ?? 'An unexpected error occurred.',
      problem.errors ?? {},
    );
  }

  return parsed as T;
}

function authHeaders(token: string, tenantId?: number): Record<string, string> {
  const headers: Record<string, string> = {
    Authorization: `Bearer ${token}`,
  };
  if (tenantId !== undefined) {
    headers['X-Tenant-Id'] = String(tenantId);
  }
  return headers;
}

export function createApiClient(): AdminApiClient {
  return {
    login(email, password) {
      return requestJson<LoginResponse>('/api/v1/auth/login', {
        method: 'POST',
        body: JSON.stringify({ email, password, device_name: 'admin-ui' }),
      });
    },

    logout(token) {
      return requestJson<void>('/api/v1/auth/logout', {
        method: 'POST',
        headers: authHeaders(token),
      });
    },

    async listEvents(token, tenantId) {
      const response = await requestJson<{ data: EventSummary[] }>('/api/v1/admin/events', {
        headers: authHeaders(token, tenantId),
      });
      return response.data;
    },

    async listTicketTypes(token, tenantId, eventId) {
      const response = await requestJson<{ data: TicketTypeItem[] }>(
        `/api/v1/admin/events/${eventId}/ticket-types`,
        {
          headers: authHeaders(token, tenantId),
        },
      );
      return response.data;
    },

    async listPriceRules(token, tenantId, eventId) {
      const response = await requestJson<{ data: PriceRuleItem[] }>(
        `/api/v1/admin/events/${eventId}/price-rules`,
        {
          headers: authHeaders(token, tenantId),
        },
      );
      return response.data;
    },

    async updatePriceRule(token, tenantId, eventId, priceRuleId, payload) {
      const response = await requestJson<{ data: PriceRuleItem }>(
        `/api/v1/admin/events/${eventId}/price-rules/${priceRuleId}`,
        {
          method: 'PATCH',
          headers: authHeaders(token, tenantId),
          body: JSON.stringify(payload),
        },
      );
      return response.data;
    },
  };
}
