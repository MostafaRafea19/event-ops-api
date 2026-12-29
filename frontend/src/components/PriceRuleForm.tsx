import { useState, type FormEvent } from 'react';
import { ApiError } from '../api/client';
import type { PriceRuleItem, UpdatePriceRulePayload } from '../api/types';

export interface PriceRuleFormProps {
  rule: PriceRuleItem;
  onSave: (ruleId: number, payload: UpdatePriceRulePayload) => Promise<void>;
  onCancel: () => void;
}

export function PriceRuleForm({ rule, onSave, onCancel }: PriceRuleFormProps) {
  const [name, setName] = useState(rule.name);
  const [code, setCode] = useState(rule.code ?? '');
  const [overridePriceMinor, setOverridePriceMinor] = useState(
    rule.override_price_minor !== null ? String(rule.override_price_minor) : '',
  );
  const [discountPercent, setDiscountPercent] = useState(
    rule.discount_percent !== null ? String(rule.discount_percent) : '',
  );
  const [startsAt, setStartsAt] = useState(rule.starts_at ?? '');
  const [endsAt, setEndsAt] = useState(rule.ends_at ?? '');
  const [isActive, setIsActive] = useState(rule.is_active);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});

  async function handleSubmit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    setSaving(true);
    setError(null);
    setFieldErrors({});

    const payload: UpdatePriceRulePayload = {
      name: name.trim(),
      is_active: isActive,
      starts_at: startsAt.trim() !== '' ? startsAt.trim() : null,
      ends_at: endsAt.trim() !== '' ? endsAt.trim() : null,
    };

    if (rule.type === 'early_bird') {
      payload.override_price_minor =
        overridePriceMinor.trim() !== '' ? Number(overridePriceMinor) : null;
    } else {
      payload.code = code.trim() !== '' ? code.trim() : null;
      payload.discount_percent = discountPercent.trim() !== '' ? Number(discountPercent) : null;
    }

    try {
      await onSave(rule.id, payload);
    } catch (err: unknown) {
      if (err instanceof ApiError) {
        setError(err.detail);
        setFieldErrors(err.fieldErrors);
      } else {
        setError('Failed to save price rule.');
      }
    } finally {
      setSaving(false);
    }
  }

  return (
    <form
      onSubmit={handleSubmit}
      noValidate
      style={{ marginTop: 20, paddingTop: 16, borderTop: '1px solid #e2e8f0' }}
      aria-labelledby="edit-rule-heading"
    >
      <h3 id="edit-rule-heading" style={{ margin: '0 0 12px', fontSize: '1rem' }}>
        Edit Price Rule
      </h3>

      {error && (
        <div className="alert-error" role="alert">
          {error}
        </div>
      )}

      <div className="form-grid">
        <div className="field">
          <label htmlFor="rule-name">Rule Name</label>
          <input
            id="rule-name"
            type="text"
            value={name}
            onChange={(e) => setName(e.target.value)}
            aria-invalid={Boolean(fieldErrors.name?.length)}
            aria-describedby={fieldErrors.name?.length ? 'rule-name-error' : undefined}
          />
          {fieldErrors.name?.[0] && (
            <p id="rule-name-error" className="field-error" role="alert">
              {fieldErrors.name[0]}
            </p>
          )}
        </div>

        {rule.type === 'early_bird' ? (
          <div className="field">
            <label htmlFor="rule-override-price">Override Price (minor units)</label>
            <input
              id="rule-override-price"
              type="number"
              value={overridePriceMinor}
              onChange={(e) => setOverridePriceMinor(e.target.value)}
              aria-invalid={Boolean(fieldErrors.override_price_minor?.length)}
              aria-describedby={
                fieldErrors.override_price_minor?.length ? 'rule-override-price-error' : undefined
              }
            />
            {fieldErrors.override_price_minor?.[0] && (
              <p id="rule-override-price-error" className="field-error" role="alert">
                {fieldErrors.override_price_minor[0]}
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
                value={code}
                onChange={(e) => setCode(e.target.value)}
                aria-invalid={Boolean(fieldErrors.code?.length)}
                aria-describedby={fieldErrors.code?.length ? 'rule-code-error' : undefined}
              />
              {fieldErrors.code?.[0] && (
                <p id="rule-code-error" className="field-error" role="alert">
                  {fieldErrors.code[0]}
                </p>
              )}
            </div>

            <div className="field">
              <label htmlFor="rule-discount-percent">Discount Percent (1-100)</label>
              <input
                id="rule-discount-percent"
                type="number"
                value={discountPercent}
                onChange={(e) => setDiscountPercent(e.target.value)}
                aria-invalid={Boolean(fieldErrors.discount_percent?.length)}
                aria-describedby={
                  fieldErrors.discount_percent?.length ? 'rule-discount-percent-error' : undefined
                }
              />
              {fieldErrors.discount_percent?.[0] && (
                <p id="rule-discount-percent-error" className="field-error" role="alert">
                  {fieldErrors.discount_percent[0]}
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
            value={startsAt}
            onChange={(e) => setStartsAt(e.target.value)}
            aria-invalid={Boolean(fieldErrors.starts_at?.length)}
            aria-describedby={fieldErrors.starts_at?.length ? 'rule-starts-at-error' : undefined}
          />
          {fieldErrors.starts_at?.[0] && (
            <p id="rule-starts-at-error" className="field-error" role="alert">
              {fieldErrors.starts_at[0]}
            </p>
          )}
        </div>

        <div className="field">
          <label htmlFor="rule-ends-at">Ends At (ISO UTC)</label>
          <input
            id="rule-ends-at"
            type="text"
            value={endsAt}
            onChange={(e) => setEndsAt(e.target.value)}
            aria-invalid={Boolean(fieldErrors.ends_at?.length)}
            aria-describedby={fieldErrors.ends_at?.length ? 'rule-ends-at-error' : undefined}
          />
          {fieldErrors.ends_at?.[0] && (
            <p id="rule-ends-at-error" className="field-error" role="alert">
              {fieldErrors.ends_at[0]}
            </p>
          )}
        </div>
      </div>

      <div className="field field-checkbox">
        <input
          id="rule-active"
          type="checkbox"
          checked={isActive}
          onChange={(e) => setIsActive(e.target.checked)}
        />
        <label htmlFor="rule-active">Rule is active</label>
      </div>

      <div className="btn-row">
        <button type="submit" className="btn btn-primary" disabled={saving}>
          {saving ? 'Saving...' : 'Save changes'}
        </button>
        <button type="button" className="btn" onClick={onCancel}>
          Cancel
        </button>
      </div>
    </form>
  );
}
