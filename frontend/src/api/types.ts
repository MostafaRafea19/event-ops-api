export type TenantRole = 'owner' | 'admin' | 'viewer';

export interface TenantMembership {
  id: number;
  name: string;
  slug: string;
  default_currency: string;
  role: TenantRole;
}

export interface AuthUser {
  id: number;
  name: string;
  email: string;
}

export interface LoginResponse {
  token: string;
  token_type: string;
  user: AuthUser;
  tenants: TenantMembership[];
}

export interface EventSummary {
  id: number;
  tenant_id: number;
  title: string;
  slug: string;
  status: 'draft' | 'published' | 'cancelled';
  timezone: string;
  currency: string;
  starts_at: string;
  ends_at: string;
}

export interface TicketTypeItem {
  id: number;
  event_id: number;
  name: string;
  base_price_minor: number;
  currency: string;
  capacity: number;
  held_quantity: number;
  sold_quantity: number;
  available_quantity: number;
  sales_starts_at: string | null;
  sales_ends_at: string | null;
}

export type PriceRuleType = 'early_bird' | 'percentage_promo';

export interface PriceRuleItem {
  id: number;
  event_id: number;
  ticket_type_id: number | null;
  type: PriceRuleType;
  name: string;
  code: string | null;
  override_price_minor: number | null;
  discount_percent: number | null;
  starts_at: string | null;
  ends_at: string | null;
  is_active: boolean;
}

export interface UpdatePriceRulePayload {
  name: string;
  is_active: boolean;
  code?: string | null;
  override_price_minor?: number | null;
  discount_percent?: number | null;
  starts_at?: string | null;
  ends_at?: string | null;
}

export interface ProblemDetailsPayload {
  type?: string;
  title?: string;
  status?: number;
  detail?: string;
  errors?: Record<string, string[]>;
}
