USE movio;

CREATE OR REPLACE VIEW courier_available_orders AS
SELECT o.*
FROM orders AS o
WHERE o.route_id IS NULL
  AND o.status = 'pending'
  AND EXISTS (
      SELECT 1
      FROM payments AS confirmed_payment
      WHERE confirmed_payment.order_id = o.order_id
        AND confirmed_payment.status = 'confirmed'
  )
  AND NOT EXISTS (
      SELECT 1
      FROM payments AS pending_payment
      WHERE pending_payment.order_id = o.order_id
        AND pending_payment.status = 'pending'
  );
