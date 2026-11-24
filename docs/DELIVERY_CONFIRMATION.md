# Delivery confirmation

Physical receiving and goods/stock entry are separate events.

1. A delivery note is recorded with physical quantities and the receiving location.
2. An authorized, location-scoped member confirms that the configured organization communication channel was notified.
3. The same confirmation records either:
   - `entered`: stock entry is complete; actor and timestamp are stored.
   - `delegated`: stock entry is still outstanding and an active organization member is assigned.
4. The assignee or another authorized member completes the delegated stock entry through the dedicated action. The record then changes to `entered`, with actor, timestamp and optional reference.

A delegated delivery must remain an open stock-entry item in operational/financial review. It must never be treated as completed merely because responsibility was assigned.

The organization channel is read from `organizations.delivery_communication_channel`; the current integration does not send Slack messages automatically. The checkbox is a human attestation that notification was sent, not proof of API delivery.

All confirmation and completion actions are tenant-bound, location-scoped, permission-checked and audited.
