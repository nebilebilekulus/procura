# Delivery confirmation

Physical receiving and goods/stock entry are separate events.

1. A delivery note is recorded with physical quantities and the receiving location.
2. An authorized, location-scoped member confirms that the configured organization communication channel was notified.
3. The same confirmation records either:
   - `entered`: stock entry is complete; actor and timestamp are stored.
   - `delegated`: stock entry remains outstanding and is handed off to procurement, management, finance or another authorized person. No individual assignee is selected.
4. Any active organization member with the required `delivery.confirm` permission and access to the receiving location may record completion of the delegated stock entry. The record then changes to `entered`, with the completing actor, timestamp and optional reference.

A delegated delivery remains an open stock-entry item until the separate completion action. Delegation alone never means that the goods have been entered into stock.

The organization channel is read from `organizations.delivery_communication_channel`; the current integration does not send Slack messages automatically. The checkbox is a human attestation that notification was sent, not proof of API delivery.

Confirmation and completion actions are tenant-bound, location-scoped, permission-checked and audited. The legacy `stock_delegated_to_membership_id` database column is retained for migration compatibility but is no longer used and remains NULL.
