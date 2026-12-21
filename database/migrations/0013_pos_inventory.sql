-- Fase 5A: punto de venta e inventario.
-- Existencias por sucursal, kardex inmutable, ventas con ticket, devoluciones, compras, traspasos e inventario físico.
-- Cada venta mueve caja e inventario en la misma transacción.

CREATE TABLE product_categories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(80) NOT NULL,
  UNIQUE KEY pcat_org_id_unique (organization_id, id),
  UNIQUE KEY pcat_org_name_unique (organization_id, name),
  CONSTRAINT pcat_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  sku VARCHAR(40) NOT NULL,
  barcode VARCHAR(64) NULL,
  name VARCHAR(150) NOT NULL,
  description VARCHAR(500) NULL,
  category_id BIGINT UNSIGNED NULL,
  cost DECIMAL(12,2) NOT NULL DEFAULT 0,
  price DECIMAL(12,2) NOT NULL,
  min_stock INT UNSIGNED NOT NULL DEFAULT 0,
  track_stock TINYINT(1) NOT NULL DEFAULT 1,
  status VARCHAR(10) NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY prod_org_id_unique (organization_id, id),
  UNIQUE KEY prod_org_sku_unique (organization_id, sku),
  UNIQUE KEY prod_org_barcode_unique (organization_id, barcode),
  KEY prod_org_name (organization_id, name),
  CONSTRAINT prod_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT prod_cat_fk FOREIGN KEY (organization_id, category_id) REFERENCES product_categories(organization_id, id),
  CONSTRAINT prod_money_chk CHECK (cost >= 0 AND price >= 0),
  CONSTRAINT prod_status_chk CHECK (status IN ('active','inactive'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existencia por sucursal. min_stock NULL = usa el mínimo del producto.
CREATE TABLE product_stocks (
  organization_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  quantity INT NOT NULL DEFAULT 0,
  min_stock INT UNSIGNED NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (product_id, branch_id),
  KEY pstk_branch (organization_id, branch_id),
  CONSTRAINT pstk_product_fk FOREIGN KEY (organization_id, product_id) REFERENCES products(organization_id, id),
  CONSTRAINT pstk_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id)
) ENGINE=InnoDB;

-- Kardex: cada cambio de existencia deja un renglón con el saldo resultante. No se modifica ni se borra.
CREATE TABLE inventory_movements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  type VARCHAR(20) NOT NULL,
  quantity INT NOT NULL,
  balance_after INT NOT NULL,
  unit_cost DECIMAL(12,2) NULL,
  doc_type VARCHAR(20) NULL,
  doc_id BIGINT UNSIGNED NULL,
  folio VARCHAR(20) NULL,
  reason VARCHAR(255) NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  KEY invm_kardex (organization_id, product_id, branch_id, id),
  KEY invm_date (organization_id, created_at),
  CONSTRAINT invm_product_fk FOREIGN KEY (organization_id, product_id) REFERENCES products(organization_id, id),
  CONSTRAINT invm_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT invm_user_fk FOREIGN KEY (organization_id, created_by) REFERENCES users(organization_id, id),
  CONSTRAINT invm_type_chk CHECK (type IN ('initial','purchase','sale','return','in','out','transfer_out','transfer_in','adjustment','count')),
  CONSTRAINT invm_qty_chk CHECK (quantity <> 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sales (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  folio VARCHAR(20) NOT NULL,
  member_id BIGINT UNSIGNED NULL,
  customer_name VARCHAR(150) NULL,
  subtotal DECIMAL(12,2) NOT NULL,
  discount DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL,
  refunded DECIMAL(12,2) NOT NULL DEFAULT 0,
  status VARCHAR(20) NOT NULL DEFAULT 'completed',
  payment_method_id BIGINT UNSIGNED NOT NULL,
  method_kind VARCHAR(20) NOT NULL,
  reference VARCHAR(100) NULL,
  received DECIMAL(12,2) NULL,
  cash_session_id BIGINT UNSIGNED NOT NULL,
  sold_by BIGINT UNSIGNED NOT NULL,
  discount_authorized_by BIGINT UNSIGNED NULL,
  discount_reason VARCHAR(255) NULL,
  idempotency_key VARCHAR(64) NOT NULL,
  created_at TIMESTAMP NOT NULL,
  UNIQUE KEY sale_org_id_unique (organization_id, id),
  UNIQUE KEY sale_folio_unique (organization_id, folio),
  UNIQUE KEY sale_idem_unique (organization_id, idempotency_key),
  KEY sale_date (organization_id, created_at),
  KEY sale_member (organization_id, member_id),
  CONSTRAINT sale_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT sale_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT sale_method_fk FOREIGN KEY (organization_id, payment_method_id) REFERENCES payment_methods(organization_id, id),
  CONSTRAINT sale_session_fk FOREIGN KEY (organization_id, cash_session_id) REFERENCES cash_sessions(organization_id, id),
  CONSTRAINT sale_user_fk FOREIGN KEY (organization_id, sold_by) REFERENCES users(organization_id, id),
  CONSTRAINT sale_math_chk CHECK (subtotal >= 0 AND discount >= 0 AND discount <= subtotal AND total = subtotal - discount AND refunded >= 0 AND refunded <= total),
  CONSTRAINT sale_status_chk CHECK (status IN ('completed','partially_returned','returned'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sale_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  sale_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  description VARCHAR(150) NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  unit_price DECIMAL(12,2) NOT NULL,
  unit_cost DECIMAL(12,2) NOT NULL,
  total DECIMAL(12,2) NOT NULL,
  returned_qty INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY si_org_id_unique (organization_id, id),
  KEY si_sale (organization_id, sale_id),
  KEY si_product (organization_id, product_id),
  CONSTRAINT si_sale_fk FOREIGN KEY (organization_id, sale_id) REFERENCES sales(organization_id, id),
  CONSTRAINT si_product_fk FOREIGN KEY (organization_id, product_id) REFERENCES products(organization_id, id),
  CONSTRAINT si_qty_chk CHECK (quantity > 0 AND returned_qty <= quantity AND unit_price >= 0 AND total = quantity * unit_price)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sale_returns (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  sale_id BIGINT UNSIGNED NOT NULL,
  folio VARCHAR(20) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  method_kind VARCHAR(20) NOT NULL,
  reason VARCHAR(255) NOT NULL,
  cash_session_id BIGINT UNSIGNED NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  UNIQUE KEY sret_org_id_unique (organization_id, id),
  UNIQUE KEY sret_folio_unique (organization_id, folio),
  KEY sret_sale (organization_id, sale_id),
  CONSTRAINT sret_sale_fk FOREIGN KEY (organization_id, sale_id) REFERENCES sales(organization_id, id),
  CONSTRAINT sret_session_fk FOREIGN KEY (organization_id, cash_session_id) REFERENCES cash_sessions(organization_id, id),
  CONSTRAINT sret_amount_chk CHECK (amount >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sale_return_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  sale_return_id BIGINT UNSIGNED NOT NULL,
  sale_item_id BIGINT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  restock TINYINT(1) NOT NULL DEFAULT 1,
  KEY sri_return (organization_id, sale_return_id),
  CONSTRAINT sri_return_fk FOREIGN KEY (organization_id, sale_return_id) REFERENCES sale_returns(organization_id, id),
  CONSTRAINT sri_item_fk FOREIGN KEY (organization_id, sale_item_id) REFERENCES sale_items(organization_id, id),
  CONSTRAINT sri_qty_chk CHECK (quantity > 0 AND amount >= 0)
) ENGINE=InnoDB;

CREATE TABLE purchases (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  folio VARCHAR(20) NOT NULL,
  supplier_id BIGINT UNSIGNED NULL,
  supplier_invoice VARCHAR(60) NULL,
  total DECIMAL(12,2) NOT NULL,
  expense_id BIGINT UNSIGNED NULL,
  notes VARCHAR(500) NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  UNIQUE KEY pur_org_id_unique (organization_id, id),
  UNIQUE KEY pur_folio_unique (organization_id, folio),
  KEY pur_date (organization_id, created_at),
  CONSTRAINT pur_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT pur_supplier_fk FOREIGN KEY (organization_id, supplier_id) REFERENCES suppliers(organization_id, id),
  CONSTRAINT pur_expense_fk FOREIGN KEY (organization_id, expense_id) REFERENCES expenses(organization_id, id),
  CONSTRAINT pur_total_chk CHECK (total >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE purchase_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  purchase_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  unit_cost DECIMAL(12,2) NOT NULL,
  total DECIMAL(12,2) NOT NULL,
  KEY puri_purchase (organization_id, purchase_id),
  CONSTRAINT puri_purchase_fk FOREIGN KEY (organization_id, purchase_id) REFERENCES purchases(organization_id, id),
  CONSTRAINT puri_product_fk FOREIGN KEY (organization_id, product_id) REFERENCES products(organization_id, id),
  CONSTRAINT puri_chk CHECK (quantity > 0 AND unit_cost >= 0)
) ENGINE=InnoDB;

CREATE TABLE stock_transfers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  folio VARCHAR(20) NOT NULL,
  from_branch_id BIGINT UNSIGNED NOT NULL,
  to_branch_id BIGINT UNSIGNED NOT NULL,
  notes VARCHAR(500) NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  UNIQUE KEY strf_org_id_unique (organization_id, id),
  UNIQUE KEY strf_folio_unique (organization_id, folio),
  CONSTRAINT strf_from_fk FOREIGN KEY (organization_id, from_branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT strf_to_fk FOREIGN KEY (organization_id, to_branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT strf_branches_chk CHECK (from_branch_id <> to_branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_transfer_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  stock_transfer_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  KEY stri_transfer (organization_id, stock_transfer_id),
  CONSTRAINT stri_transfer_fk FOREIGN KEY (organization_id, stock_transfer_id) REFERENCES stock_transfers(organization_id, id),
  CONSTRAINT stri_product_fk FOREIGN KEY (organization_id, product_id) REFERENCES products(organization_id, id),
  CONSTRAINT stri_qty_chk CHECK (quantity > 0)
) ENGINE=InnoDB;

-- Inventario físico: se toma la existencia del sistema al abrir el conteo y al aplicarlo se ajusta la diferencia.
CREATE TABLE inventory_counts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  folio VARCHAR(20) NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'open',
  notes VARCHAR(500) NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  applied_by BIGINT UNSIGNED NULL,
  applied_at TIMESTAMP NULL,
  UNIQUE KEY icnt_org_id_unique (organization_id, id),
  UNIQUE KEY icnt_folio_unique (organization_id, folio),
  CONSTRAINT icnt_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT icnt_status_chk CHECK (status IN ('open','applied','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_count_items (
  organization_id BIGINT UNSIGNED NOT NULL,
  inventory_count_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  expected INT NOT NULL,
  counted INT UNSIGNED NULL,
  PRIMARY KEY (inventory_count_id, product_id),
  CONSTRAINT icnti_count_fk FOREIGN KEY (organization_id, inventory_count_id) REFERENCES inventory_counts(organization_id, id),
  CONSTRAINT icnti_product_fk FOREIGN KEY (organization_id, product_id) REFERENCES products(organization_id, id)
) ENGINE=InnoDB;

-- Las ventas y devoluciones también mueven la caja.
ALTER TABLE cash_movements ADD COLUMN sale_id BIGINT UNSIGNED NULL AFTER expense_id, ADD COLUMN sale_return_id BIGINT UNSIGNED NULL AFTER sale_id;
ALTER TABLE cash_movements DROP CONSTRAINT cm_type_chk;
ALTER TABLE cash_movements ADD CONSTRAINT cm_type_chk CHECK (type IN ('opening','payment','reversal','income','expense','withdrawal','sale','sale_return'));
