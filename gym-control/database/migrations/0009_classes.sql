-- Fase 4: clases y reservaciones.
-- Se separan tres eventos: la reserva (class_bookings), la asistencia (class_bookings.attended_at)
-- y el consumo de una sesión del paquete (class_consumptions, uno por reserva como máximo).

CREATE TABLE activities (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(80) NOT NULL,
  description VARCHAR(500) NULL,
  color CHAR(7) NOT NULL DEFAULT '#2563eb',
  default_capacity SMALLINT UNSIGNED NOT NULL DEFAULT 20,
  default_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL,
  updated_at TIMESTAMP NOT NULL,
  UNIQUE KEY clact_org_id_unique (organization_id, id),
  UNIQUE KEY clact_org_name_unique (organization_id, name),
  CONSTRAINT clact_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT clact_status_chk CHECK (status IN ('active','inactive')),
  CONSTRAINT clact_cap_chk CHECK (default_capacity BETWEEN 1 AND 500),
  CONSTRAINT clact_min_chk CHECK (default_minutes BETWEEN 5 AND 600)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE instructors (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  phone VARCHAR(30) NULL,
  email VARCHAR(190) NULL,
  user_id BIGINT UNSIGNED NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL,
  updated_at TIMESTAMP NOT NULL,
  UNIQUE KEY clins_org_id_unique (organization_id, id),
  CONSTRAINT clins_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT clins_user_fk FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT clins_status_chk CHECK (status IN ('active','inactive'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Horario recurrente: genera sesiones semana a semana.
CREATE TABLE class_schedules (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  activity_id BIGINT UNSIGNED NOT NULL,
  instructor_id BIGINT UNSIGNED NULL,
  weekday TINYINT UNSIGNED NOT NULL,
  start_time TIME NOT NULL,
  minutes SMALLINT UNSIGNED NOT NULL,
  capacity SMALLINT UNSIGNED NOT NULL,
  room VARCHAR(60) NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL,
  updated_at TIMESTAMP NOT NULL,
  UNIQUE KEY clsch_org_id_unique (organization_id, id),
  CONSTRAINT clsch_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT clsch_act_fk FOREIGN KEY (organization_id, activity_id) REFERENCES activities(organization_id, id),
  CONSTRAINT clsch_ins_fk FOREIGN KEY (organization_id, instructor_id) REFERENCES instructors(organization_id, id),
  CONSTRAINT clsch_wd_chk CHECK (weekday BETWEEN 1 AND 7),
  CONSTRAINT clsch_cap_chk CHECK (capacity BETWEEN 1 AND 500),
  CONSTRAINT clsch_min_chk CHECK (minutes BETWEEN 5 AND 600),
  CONSTRAINT clsch_status_chk CHECK (status IN ('active','inactive'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sesión concreta (de un horario o individual). booked_count nunca supera capacity: lo garantiza un CHECK.
CREATE TABLE class_sessions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  activity_id BIGINT UNSIGNED NOT NULL,
  instructor_id BIGINT UNSIGNED NULL,
  schedule_id BIGINT UNSIGNED NULL,
  starts_at DATETIME NOT NULL,
  ends_at DATETIME NOT NULL,
  capacity SMALLINT UNSIGNED NOT NULL,
  booked_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  room VARCHAR(60) NULL,
  notes VARCHAR(500) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'scheduled',
  closed_at TIMESTAMP NULL,
  cancelled_reason VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL,
  updated_at TIMESTAMP NOT NULL,
  UNIQUE KEY clses_org_id_unique (organization_id, id),
  UNIQUE KEY clses_schedule_start_unique (schedule_id, starts_at),
  KEY clses_when (organization_id, branch_id, starts_at),
  CONSTRAINT clses_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT clses_act_fk FOREIGN KEY (organization_id, activity_id) REFERENCES activities(organization_id, id),
  CONSTRAINT clses_ins_fk FOREIGN KEY (organization_id, instructor_id) REFERENCES instructors(organization_id, id),
  CONSTRAINT clses_sched_fk FOREIGN KEY (organization_id, schedule_id) REFERENCES class_schedules(organization_id, id),
  CONSTRAINT clses_count_chk CHECK (booked_count <= capacity),
  CONSTRAINT clses_time_chk CHECK (ends_at > starts_at),
  CONSTRAINT clses_status_chk CHECK (status IN ('scheduled','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reserva: una por socio y sesión (si cancela y vuelve a reservar se reutiliza la fila).
CREATE TABLE class_bookings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  session_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  member_membership_id BIGINT UNSIGNED NULL,
  status VARCHAR(20) NOT NULL,
  waitlist_at TIMESTAMP NULL,
  booked_at TIMESTAMP NULL,
  cancelled_at TIMESTAMP NULL,
  attended_at TIMESTAMP NULL,
  source VARCHAR(20) NOT NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL,
  updated_at TIMESTAMP NOT NULL,
  UNIQUE KEY clbk_org_id_unique (organization_id, id),
  UNIQUE KEY clbk_session_member_unique (session_id, member_id),
  KEY clbk_member (organization_id, member_id, status),
  CONSTRAINT clbk_session_fk FOREIGN KEY (organization_id, session_id) REFERENCES class_sessions(organization_id, id),
  CONSTRAINT clbk_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT clbk_status_chk CHECK (status IN ('booked','waitlist','cancelled','late_cancel','attended','no_show','session_cancelled')),
  CONSTRAINT clbk_source_chk CHECK (source IN ('staff','portal'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Consumo de una sesión del paquete del socio: por asistencia o como penalización. Inmutable.
CREATE TABLE class_consumptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  booking_id BIGINT UNSIGNED NOT NULL,
  member_membership_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(20) NOT NULL,
  created_at TIMESTAMP NOT NULL,
  UNIQUE KEY clcc_booking_unique (booking_id),
  CONSTRAINT clcc_booking_fk FOREIGN KEY (organization_id, booking_id) REFERENCES class_bookings(organization_id, id),
  CONSTRAINT clcc_reason_chk CHECK (reason IN ('attended','late_cancel','no_show'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Actividades incluidas en cada plan (sin filas = incluye todas).
CREATE TABLE membership_plan_activities (
  organization_id BIGINT UNSIGNED NOT NULL,
  membership_plan_id BIGINT UNSIGNED NOT NULL,
  activity_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (membership_plan_id, activity_id),
  CONSTRAINT clmpa_plan_fk FOREIGN KEY (organization_id, membership_plan_id) REFERENCES membership_plans(organization_id, id) ON DELETE CASCADE,
  CONSTRAINT clmpa_act_fk FOREIGN KEY (organization_id, activity_id) REFERENCES activities(organization_id, id)
) ENGINE=InnoDB;

-- Bloqueo temporal de reservas por inasistencias.
ALTER TABLE members ADD COLUMN booking_blocked_until DATE NULL;
