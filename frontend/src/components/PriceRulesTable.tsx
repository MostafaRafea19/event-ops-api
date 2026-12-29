import type { PriceRuleItem } from '../api/types';

export interface PriceRulesTableProps {
  currency: string;
  priceRules: PriceRuleItem[];
  loading: boolean;
  canEdit: boolean;
  onEdit: (rule: PriceRuleItem) => void;
}

function formatMoney(minor: number, currency: string): string {
  return `${currency} ${(minor / 100).toFixed(2)}`;
}

export function PriceRulesTable({
  currency,
  priceRules,
  loading,
  canEdit,
  onEdit,
}: PriceRulesTableProps) {
  if (loading) {
    return <p className="muted">Loading price rules...</p>;
  }

  if (priceRules.length === 0) {
    return <p className="muted">No price rules configured for this event.</p>;
  }

  return (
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
                ? formatMoney(rule.override_price_minor, currency)
                : `${rule.code ?? ''} (${rule.discount_percent ?? 0}% off)`}
            </td>
            <td>
              <span className={`badge ${rule.is_active ? 'badge-active' : 'badge-inactive'}`}>
                {rule.is_active ? 'Active' : 'Inactive'}
              </span>
            </td>
            {canEdit && (
              <td>
                <button type="button" className="btn" onClick={() => onEdit(rule)}>
                  Edit
                </button>
              </td>
            )}
          </tr>
        ))}
      </tbody>
    </table>
  );
}
