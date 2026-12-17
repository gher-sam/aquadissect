const roleLabels = Object.freeze({
  student: 'Student',
  instructor: 'Instructor',
  program_head: 'Program Head',
  admin: 'Administrator',
});

export function roleLabel(role, fallback = 'Unknown role') {
  return Object.hasOwn(roleLabels, role) ? roleLabels[role] : fallback;
}

export function titleCase(value) {
  return value.charAt(0).toUpperCase() + value.slice(1);
}

export function escapeHtml(value) {
  return String(value)
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#039;');
}
