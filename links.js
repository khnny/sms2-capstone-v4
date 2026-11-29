/*
 * Subsystem cards on the bestlinksms2portal.com landing page.
 *
 * To add a subsystem: copy one { ... } block, paste it into the list
 * (put a comma between blocks), and change the values. Then push to GitHub.
 * When a module goes live, fill in its url and change status to "live".
 *
 *   name        Card title
 *   short       Small label above the title (e.g. "SMS2 · Research")
 *   description One or two sentences
 *   url         Full https link. Leave "" if it is not live yet.
 *   icon        research | student | enroll | enrollment | curriculum | accreditation | finance
 *               | hr | calendar | cocurricular | lms | library | clinic | guidance | admin | grades | folder
 *   color       blue | green | orange | purple | red | yellow | teal | lime | indigo | ink | amber | rose
 *               (each SMS2 module has its own color from the module list)
 *   status      "live" (big card with an Open button) or "soon" (small "Coming soon" tile)
 *   who         Who uses it (shown on the card)
 *   quick       Optional. Short "I am a..." label for the Quick open buttons in the header
 *               (e.g. "Student"). Leave it out to skip.
 */
window.SUBSYSTEMS = [
  {
    name: "CRAD",
    short: "SMS2 · Research & Development",
    description: "Research titles, coordinators and advisers, chapters, progress updates, panel defenses, payments and clearance.",
    url: "https://crad.bestlinksms2portal.com",
    icon: "research",
    color: "ink",
    status: "live",
    who: "Staff, faculty and students",
    quick: "Staff & faculty"
  },
  {
    name: "Student Portal",
    short: "SMS2 · CRAD for students",
    description: "Students sign in with their SMS2 account to follow their research, defenses, clearance, announcements and notifications.",
    url: "https://student.bestlinksms2portal.com/login.php?go=1",
    icon: "student",
    color: "ink",
    status: "live",
    who: "Students",
    quick: "Student"
  },
  {
    name: "Enrollment Management",
    short: "SMS2 · Enrollment",
    description: "Online pre-registration, enrollment validation, ID numbers, section assignment and waiting lists.",
    url: "", icon: "enroll", color: "blue", status: "soon",
    who: "Students and admissions"
  },
  {
    name: "Registrar (SIS)",
    short: "SMS2 · Student Information System",
    description: "Student records, academic history, document requests like Form 137 and Good Moral, and masterlists.",
    url: "", icon: "enrollment", color: "green", status: "soon",
    who: "Registrar staff and students"
  },
  {
    name: "Curriculum & Subjects",
    short: "SMS2 · Curriculum",
    description: "Curriculum builder, prerequisites, electives, subject offerings and CHED/DepEd compliance.",
    url: "", icon: "curriculum", color: "orange", status: "soon",
    who: "Deans and program heads"
  },
  {
    name: "Accreditation",
    short: "SMS2 · Accreditation",
    description: "Accreditation documents, self-assessment reports, compliance tracking and accreditor visits.",
    url: "", icon: "accreditation", color: "purple", status: "soon",
    who: "QA office"
  },
  {
    name: "Payment Management",
    short: "SMS2 · Payments",
    description: "Billing and invoicing, online payments, fees, scholarships and student ledgers.",
    url: "", icon: "finance", color: "red", status: "soon",
    who: "Students and cashier"
  },
  {
    name: "Faculty Management",
    short: "SMS2 · Faculty",
    description: "Faculty profiles, teaching load, attendance, leave, salary and evaluations.",
    url: "", icon: "hr", color: "yellow", status: "soon",
    who: "Faculty and HR"
  },
  {
    name: "Class Scheduling",
    short: "SMS2 · Scheduling",
    description: "Section and teacher schedules, conflict checker, exam timetables and room availability.",
    url: "", icon: "calendar", color: "teal", status: "soon",
    who: "Registrar and deans"
  },
  {
    name: "Co-curricular",
    short: "SMS2 · Clubs & activities",
    description: "Club registration and memberships, officer elections, events and attendance.",
    url: "", icon: "cocurricular", color: "lime", status: "soon",
    who: "Students and club advisers"
  },
  {
    name: "Online Learning & LMS",
    short: "SMS2 · LMS",
    description: "Class portal, lessons, assignments, online quizzes and virtual class links.",
    url: "", icon: "lms", color: "indigo", status: "soon",
    who: "Faculty and students"
  }
];
