-- Nuevo permiso: administrar actividades, instructores, horarios y reglas de clases.
-- Se otorga a los roles que ya podían cancelar clases (gerente, administrador de sucursal y roles personalizados equivalentes).
INSERT IGNORE INTO permissions (`key`, module, action, description) VALUES ('classes.manage', 'classes', 'manage', 'Clases y reservaciones: Administrar horarios y catálogos');
INSERT IGNORE INTO permission_role (role_id, permission_id)
  SELECT pr.role_id, (SELECT id FROM permissions WHERE `key` = 'classes.manage')
  FROM permission_role pr JOIN permissions p ON p.id = pr.permission_id WHERE p.`key` = 'classes.cancel';
