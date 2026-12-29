import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { ApiError, type AdminApiClient } from './api/client';
import type { EventSummary, LoginResponse, PriceRuleItem, TicketTypeItem } from './api/types';
import { App } from './App';

function makeLoginResponse(role: 'owner' | 'admin' | 'viewer' = 'owner'): LoginResponse {
  return {
    token: 'plain-in-memory-token',
    token_type: 'Bearer',
    user: { id: 1, name: 'Demo User', email: `${role}@acme.test` },
    tenants: [
      { id: 10, name: 'Acme Events', slug: 'acme-events', default_currency: 'USD', role },
    ],
  };
}

const sampleEvent: EventSummary = {
  id: 100,
  tenant_id: 10,
  title: 'Summer Tech Summit',
  slug: 'summer-tech-summit',
  status: 'published',
  timezone: 'UTC',
  currency: 'USD',
  starts_at: '2026-08-01T18:00:00Z',
  ends_at: '2026-08-01T22:00:00Z',
};

const sampleTicketTypes: TicketTypeItem[] = [
  {
    id: 1,
    event_id: 100,
    name: 'General Admission',
    base_price_minor: 5000,
    currency: 'USD',
    capacity: 100,
    held_quantity: 5,
    sold_quantity: 40,
    available_quantity: 55,
    sales_starts_at: null,
    sales_ends_at: null,
  },
];

const samplePriceRules: PriceRuleItem[] = [
  {
    id: 7,
    event_id: 100,
    ticket_type_id: null,
    type: 'percentage_promo',
    name: 'Launch Promo',
    code: 'LAUNCH15',
    override_price_minor: null,
    discount_percent: 15,
    starts_at: '2026-07-01T00:00:00Z',
    ends_at: '2026-08-01T00:00:00Z',
    is_active: true,
  },
];

function createMockClient(overrides: Partial<AdminApiClient> = {}): AdminApiClient {
  return {
    login: vi.fn().mockResolvedValue(makeLoginResponse('owner')),
    logout: vi.fn().mockResolvedValue(undefined),
    listEvents: vi.fn().mockResolvedValue([sampleEvent]),
    listTicketTypes: vi.fn().mockResolvedValue(sampleTicketTypes),
    listPriceRules: vi.fn().mockResolvedValue(samplePriceRules),
    updatePriceRule: vi.fn().mockImplementation(async (_t, _tid, _eid, id, payload) => ({
      ...samplePriceRules[0]!,
      id,
      name: payload.name,
      code: payload.code ?? samplePriceRules[0]!.code,
      discount_percent: payload.discount_percent ?? samplePriceRules[0]!.discount_percent,
      is_active: payload.is_active,
    })),
    ...overrides,
  };
}

async function signIn(user: ReturnType<typeof userEvent.setup>, email = 'owner@acme.test') {
  await user.type(screen.getByLabelText('Email'), email);
  await user.type(screen.getByLabelText('Password'), 'password');
  await user.click(screen.getByRole('button', { name: 'Sign in' }));
}

describe('Event Ops Admin Page', () => {
  it('logs in as owner, displays ticket inventory metrics, edits a price rule, and keeps token in memory only', async () => {
    const user = userEvent.setup();
    const client = createMockClient();
    const storageSpy = vi.spyOn(Storage.prototype, 'setItem');

    render(<App apiClient={client} />);
    await signIn(user);

    expect(await screen.findByText('Ticket Inventory — Summer Tech Summit')).toBeInTheDocument();
    await screen.findByText('General Admission');

    const inventoryTable = screen.getAllByRole('table')[0]!;
    const row = within(inventoryTable).getByText('General Admission').closest('tr')!;
    expect(within(row).getByText('100')).toBeInTheDocument();
    expect(within(row).getByText('5')).toBeInTheDocument();
    expect(within(row).getByText('40')).toBeInTheDocument();
    expect(within(row).getByText('55')).toBeInTheDocument();

    // Token must not be persisted to browser storage.
    expect(storageSpy).not.toHaveBeenCalled();

    await user.click(screen.getByRole('button', { name: 'Edit' }));
    const nameInput = screen.getByLabelText('Rule Name');
    await user.clear(nameInput);
    await user.type(nameInput, 'Launch Promo Updated');

    const discountInput = screen.getByLabelText('Discount Percent (1-100)');
    await user.clear(discountInput);
    await user.type(discountInput, '20');

    await user.click(screen.getByRole('button', { name: 'Save changes' }));

    expect(await screen.findByRole('status')).toHaveTextContent('Saved "Launch Promo Updated".');
    expect(client.updatePriceRule).toHaveBeenCalledWith(
      'plain-in-memory-token',
      10,
      100,
      7,
      expect.objectContaining({
        name: 'Launch Promo Updated',
        discount_percent: 20,
      }),
    );
  });

  it('displays 422 validation errors on their corresponding form fields', async () => {
    const user = userEvent.setup();
    const client = createMockClient({
      updatePriceRule: vi.fn().mockRejectedValue(
        new ApiError(422, 'Unprocessable Content', 'The given data was invalid.', {
          discount_percent: ['The discount percent field must not be greater than 100.'],
          ends_at: ['The ends at field must be a date after starts at.'],
        }),
      ),
    });

    render(<App apiClient={client} />);
    await signIn(user);

    await screen.findByText('Launch Promo');
    await user.click(screen.getByRole('button', { name: 'Edit' }));
    await user.click(screen.getByRole('button', { name: 'Save changes' }));

    expect(
      await screen.findByText('The discount percent field must not be greater than 100.'),
    ).toBeInTheDocument();
    expect(screen.getByText('The ends at field must be a date after starts at.')).toBeInTheDocument();
    expect(screen.getByLabelText('Discount Percent (1-100)')).toHaveAttribute('aria-invalid', 'true');
    expect(screen.getByLabelText('Ends At (ISO UTC)')).toHaveAttribute('aria-invalid', 'true');
  });

  it('hides edit controls when logged in as a viewer', async () => {
    const user = userEvent.setup();
    const client = createMockClient({
      login: vi.fn().mockResolvedValue(makeLoginResponse('viewer')),
    });

    render(<App apiClient={client} />);
    await signIn(user, 'viewer@acme.test');

    expect(await screen.findByText('Launch Promo')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Edit' })).not.toBeInTheDocument();
    expect(screen.queryByText('Actions')).not.toBeInTheDocument();
  });

  it('renders empty and error states cleanly', async () => {
    const user = userEvent.setup();
    const emptyClient = createMockClient({
      listTicketTypes: vi.fn().mockResolvedValue([]),
      listPriceRules: vi.fn().mockResolvedValue([]),
    });

    const { unmount } = render(<App apiClient={emptyClient} />);
    await signIn(user);

    expect(await screen.findByText('No ticket types configured for this event.')).toBeInTheDocument();
    expect(screen.getByText('No price rules configured for this event.')).toBeInTheDocument();
    unmount();

    const failingClient = createMockClient({
      listTicketTypes: vi.fn().mockRejectedValue(new ApiError(500, 'Server Error', 'Database unavailable.')),
    });

    render(<App apiClient={failingClient} />);
    await signIn(user);

    expect(await screen.findByRole('alert')).toHaveTextContent('Database unavailable.');
  });
});
