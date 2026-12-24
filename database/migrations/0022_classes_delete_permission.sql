-- Nuevo permiso: eliminar actividades e instructores. Se otorga a los roles que ya administran los catálogos de clases.
INSERT IGNORE INTO permissions (`key`, module, action, description) VALUES ('classes.delete', 'classes', 'delete', 'Eliminar · Clases y reservaciones');
INSERT IGNORE INTO permission_role (role_id, permission_id)
  SELECT pr.role_id, (SELECT id FROM permissions WHERE `key` = 'classes.delete')
  FROM permission_role pr JOIN permissions p ON p.id = pr.permission_id WHERE p.`key` = 'classes.manage';
