-- Horarios con varios días: los registros de un mismo horario comparten group_key (uno por día de la semana).
-- Un día quitado de un horario queda 'archived' (se conserva por las clases ya reservadas que lo referencian).
ALTER TABLE class_schedules ADD COLUMN group_key CHAR(32) NULL AFTER branch_id;
ALTER TABLE class_schedules DROP CONSTRAINT clsch_status_chk;
ALTER TABLE class_schedules ADD CONSTRAINT clsch_status_chk CHECK (status IN ('active','inactive','archived'));
-- Agrupa los horarios existentes que solo difieren en el día.
UPDATE class_schedules SET group_key = MD5(CONCAT_WS('|', organization_id, branch_id, activity_id, IFNULL(instructor_id, ''), start_time, minutes,
  capacity, IFNULL(room, ''), starts_on, IFNULL(ends_on, ''), status)) WHERE group_key IS NULL;
-- Si quedaran dos días iguales en un grupo, el segundo se separa en su propio grupo.
UPDATE class_schedules s JOIN (SELECT group_key, weekday, MIN(id) AS keep_id FROM class_schedules GROUP BY group_key, weekday HAVING COUNT(*) > 1) d
  ON d.group_key = s.group_key AND d.weekday = s.weekday AND s.id <> d.keep_id
  SET s.group_key = MD5(CONCAT('solo|', s.id));
ALTER TABLE class_schedules ADD KEY clsch_group (organization_id, group_key);
