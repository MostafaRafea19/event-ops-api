import type { TicketTypeItem } from '../api/types';

export interface InventoryTableProps {
  eventTitle: string;
  ticketTypes: TicketTypeItem[];
  loading: boolean;
}

function formatMoney(minor: number, currency: string): string {
  return `${currency} ${(minor / 100).toFixed(2)}`;
}

export function InventoryTable({ eventTitle, ticketTypes, loading }: InventoryTableProps) {
  return (
    <section className="card" aria-labelledby="inventory-heading">
      <h2 id="inventory-heading">Ticket Inventory — {eventTitle}</h2>
      {loading ? (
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
  );
}
