<?php

namespace Database\Seeders;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\CourseStaff;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\Program;
use App\Models\University;
use App\Models\User;
use App\Services\PrivateFiles;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The demonstration seeder must not run in production.');
        }

        $password = (string) (config('margin.seed_admin_password') ?: 'Local-Only-ChangeMe!123');
        $university = University::query()->firstOrCreate(['code' => 'MARGIN'], ['name' => 'Margin University']);
        $department = Department::query()->firstOrCreate(
            ['university_id' => $university->id, 'code' => 'SEC'],
            ['name' => 'Cybersecurity'],
        );
        $program = Program::query()->firstOrCreate(
            ['university_id' => $university->id, 'code' => 'BSC-SEC'],
            ['name' => 'BSc Cybersecurity'],
        );
        $program->departments()->syncWithoutDetaching([$department->id => ['university_id' => $university->id]]);
        $platformAdmin = $this->user('Platform Admin', 'admin@margin.test', 'platform_admin', $password);
        $universityAdmin = $this->user('University Admin', 'university-admin@margin.test', 'university_admin', $password, $university->id);
        $departmentAdmin = $this->user('Department Admin', 'department-admin@margin.test', 'department_admin', $password, $university->id, $department->id);
        $lecturer = $this->user('Demo Lecturer', 'lecturer@margin.test', 'lecturer', $password, $university->id, $department->id);
        $teachingAssistant = $this->user('Teaching Assistant', 'teaching-assistant@margin.test', 'teaching_assistant', $password, $university->id, $department->id);
        $student = $this->user('Demo Student', 'student@margin.test', 'student', $password, $university->id, $department->id);

        $courseDefinitions = [
            [
                'code' => 'SEC101',
                'name' => 'Security Fundamentals',
                'description' => 'Core principles of information security, risk, and defensive thinking.',
                'assignments' => [
                    ['title' => 'Security Risk Assessment', 'description' => 'Assess the risks and controls for a fictional university service.', 'max_score' => 100, 'due_days' => 3],
                    ['title' => 'Threat Modeling Exercise', 'description' => 'Create a structured threat model for a small web application.', 'max_score' => 80, 'due_days' => 10],
                ],
            ],
            [
                'code' => 'SEC202',
                'name' => 'Web Application Security',
                'description' => 'Secure web architecture, common vulnerabilities, and practical mitigations.',
                'assignments' => [
                    ['title' => 'OWASP Review', 'description' => 'Review a sample application against the OWASP Top 10.', 'max_score' => 100, 'due_days' => 5],
                    ['title' => 'Secure Session Design', 'description' => 'Design a secure cookie-session authentication flow.', 'max_score' => 75, 'due_days' => 14],
                ],
            ],
            [
                'code' => 'SEC240',
                'name' => 'Secure Software Engineering',
                'description' => 'Security requirements, secure coding, review, and software assurance.',
                'assignments' => [
                    ['title' => 'Secure Requirements Brief', 'description' => 'Write measurable security requirements for an LMS feature.', 'max_score' => 60, 'due_days' => 7],
                    ['title' => 'Code Review Report', 'description' => 'Identify and prioritize security issues in a supplied code sample.', 'max_score' => 100, 'due_days' => 16],
                ],
            ],
            [
                'code' => 'SEC260',
                'name' => 'Network Defense',
                'description' => 'Network monitoring, segmentation, incident response, and defensive operations.',
                'assignments' => [
                    ['title' => 'Network Segmentation Plan', 'description' => 'Propose a segmented network design for a university department.', 'max_score' => 90, 'due_days' => 9],
                    ['title' => 'Incident Triage Worksheet', 'description' => 'Analyze alerts and document an incident-triage sequence.', 'max_score' => 70, 'due_days' => 18],
                ],
            ],
        ];

        // A small class of fictional students so the lecturer's submission
        // and grade lists have more than one row. Each takes some courses.
        $classmates = [];
        foreach ([
            ['Omar Farouk', 'omar.farouk@margin.test', [0, 1, 2, 3]],
            ['Lina Saleh', 'lina.saleh@margin.test', [0, 1, 3]],
            ['Youssef Nabil', 'youssef.nabil@margin.test', [0, 2]],
            ['Sara Mostafa', 'sara.mostafa@margin.test', [1, 2, 3]],
            ['Karim Hassan', 'karim.hassan@margin.test', [0, 3]],
        ] as [$name, $email, $courseIndexes]) {
            $classmates[] = [$this->user($name, $email, 'student', $password, $university->id, $department->id), $courseIndexes];
        }

        $courses = [];
        $courseAssignments = [];
        foreach ($courseDefinitions as $definition) {
            $course = $courses[] = Course::query()->updateOrCreate(
                ['university_id' => $university->id, 'code' => $definition['code']],
                ['name' => $definition['name'], 'description' => $definition['description'], 'department_id' => $department->id],
            );
            $course->programs()->syncWithoutDetaching([$program->id => ['university_id' => $university->id]]);
            CourseStaff::query()->firstOrCreate(['course_id' => $course->id, 'user_id' => $lecturer->id]);
            CourseStaff::query()->firstOrCreate(['course_id' => $course->id, 'user_id' => $teachingAssistant->id]);
            Enrollment::query()->updateOrCreate(
                ['course_id' => $course->id, 'student_id' => $student->id],
                ['status' => 'active'],
            );

            foreach ($classmates as [$classmate, $courseIndexes]) {
                if (in_array(count($courses) - 1, $courseIndexes, true)) {
                    Enrollment::query()->updateOrCreate(
                        ['course_id' => $course->id, 'student_id' => $classmate->id],
                        ['status' => 'active'],
                    );
                }
            }

            foreach ($definition['assignments'] as $assignment) {
                $courseAssignments[$course->id][] = Assignment::query()->updateOrCreate(
                    ['course_id' => $course->id, 'title' => $assignment['title']],
                    [
                        'created_by' => $lecturer->id,
                        'description' => $assignment['description'],
                        'max_score' => $assignment['max_score'],
                        'due_at' => now()->addDays($assignment['due_days'])->setTime(23, 59),
                        'published_at' => now(),
                    ],
                );
            }
        }

        $this->seedDemoActivity($courses, $lecturer, $universityAdmin, $student);
        $this->seedSubmissionsAndGrades(
            $courseAssignments,
            array_merge([$student], array_column($classmates, 0)),
            $lecturer,
            $teachingAssistant,
        );
        $this->seedMaterials($courses, $lecturer);

        $this->command?->warn('Local demo accounts use MARGIN_SEED_ADMIN_PASSWORD or the documented local-only fallback.');
        $this->command?->line("Platform administrator: {$platformAdmin->email}");
        $this->command?->line("University administrator: {$universityAdmin->email}");
        $this->command?->line("Department administrator: {$departmentAdmin->email}");
        $this->command?->line("Teaching assistant: {$teachingAssistant->email}");
    }

    /**
     * Demonstration content so the attendance, announcements, calendar and
     * notifications pages have something to show. Re-running the seeder
     * updates these rows instead of adding duplicates.
     *
     * @param  list<Course>  $courses
     */
    private function seedDemoActivity(array $courses, User $lecturer, User $universityAdmin, User $student): void
    {
        $statusPattern = [
            ['present', null], ['present', null], ['late', 'Arrived 10 minutes late.'], ['present', null],
            ['absent', null], ['present', null], ['excused', 'Medical note received.'], ['present', null],
        ];
        $announcements = [
            'SEC101' => ['Welcome to Security Fundamentals', 'Welcome! Lecture slides are in Materials before each session. Bring questions about the risk assessment to Thursday\'s lab.'],
            'SEC202' => ['OWASP review: extra lab hours', 'There will be an extra lab hour on Wednesday at 14:00 for anyone who wants help with the OWASP review.'],
            'SEC240' => ['Code review report: sample code posted', 'The sample code for the code review report is now in Materials. Focus on input handling and authentication.'],
            'SEC260' => ['Guest lecture on incident response', 'Next week a guest speaker from a security operations centre will walk through a real incident timeline.'],
        ];
        $events = [
            'SEC101' => ['Lab: password cracking defences', 2, 10, 2],
            'SEC202' => ['Midterm review session', 6, 12, 2],
            'SEC240' => ['Secure coding workshop', 11, 9, 3],
            'SEC260' => ['Guest lecture: incident response', 8, 15, 1],
        ];

        foreach ($courses as $c => $course) {
            // Four past weekly sessions per course, with a mix of attendance statuses.
            for ($week = 4; $week >= 1; $week--) {
                $title = 'Week '.(5 - $week).' lecture';
                DB::table('attendance_sessions')->updateOrInsert(
                    ['course_id' => $course->id, 'title' => $title],
                    ['created_by' => $lecturer->id, 'held_at' => now()->subWeeks($week)->setTime(9 + $c, 0), 'created_at' => now(), 'updated_at' => now()],
                );
                $sessionId = DB::table('attendance_sessions')->where('course_id', $course->id)->where('title', $title)->value('id');
                [$status, $notes] = $statusPattern[($c * 2 + $week) % count($statusPattern)];
                DB::table('attendance_records')->updateOrInsert(
                    ['attendance_session_id' => $sessionId, 'student_id' => $student->id],
                    ['status' => $status, 'notes' => $notes, 'created_at' => now(), 'updated_at' => now()],
                );
            }

            [$title, $body] = $announcements[$course->code];
            DB::table('announcements')->updateOrInsert(
                ['course_id' => $course->id, 'title' => $title],
                ['university_id' => $course->university_id, 'created_by' => $lecturer->id, 'body' => $body, 'published_at' => now()->subDays(1 + $c), 'created_at' => now(), 'updated_at' => now()],
            );

            [$title, $inDays, $hour, $hours] = $events[$course->code];
            $startsAt = now()->addDays($inDays)->setTime($hour, 0);
            DB::table('calendar_events')->updateOrInsert(
                ['course_id' => $course->id, 'title' => $title],
                ['university_id' => $course->university_id, 'created_by' => $lecturer->id, 'description' => $course->name, 'starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addHours($hours), 'visibility' => 'course', 'created_at' => now(), 'updated_at' => now()],
            );
        }

        DB::table('announcements')->updateOrInsert(
            ['course_id' => null, 'title' => 'Library opening hours extended'],
            ['university_id' => $universityAdmin->university_id, 'created_by' => $universityAdmin->id, 'body' => 'During the assessment period the university library is open until 22:00 on weekdays.', 'published_at' => now()->subHours(6), 'created_at' => now(), 'updated_at' => now()],
        );

        $notifications = [
            ['announcement', 'New announcement: Guest lecture on incident response', 'Network Defense has a new announcement.', null],
            ['attendance', 'Attendance recorded', 'Your attendance for Week 4 lecture has been recorded.', null],
            ['assignment', 'Deadline soon: Security Risk Assessment', 'Security Risk Assessment is due in 3 days.', now()->subDay()],
        ];
        foreach ($notifications as [$type, $title, $message, $readAt]) {
            DB::table('lms_notifications')->updateOrInsert(
                ['user_id' => $student->id, 'title' => $title],
                ['type' => $type, 'message' => $message, 'read_at' => $readAt, 'created_at' => now(), 'updated_at' => now()],
            );
        }
    }

    /**
     * First attempts for the seeded students, and grades for most of them, so
     * the submissions, grades and grade summary pages have data. The first
     * assignment of each course is mostly graded and published; the second is
     * mostly submitted but not yet graded ("to review"). Fixed patterns, not
     * random, so re-seeding gives the same data. Only attempt 1 and its grade
     * are touched, so work added through the app is kept.
     *
     * @param  array<int, list<Assignment>>  $courseAssignments
     * @param  list<User>  $students
     */
    private function seedSubmissionsAndGrades(array $courseAssignments, array $students, User $lecturer, User $teachingAssistant): void
    {
        $answers = [
            'Attached is my report. I focused on the highest-impact risks first and mapped each one to a control.',
            'My submission covers the scenario step by step, with a table of findings and the mitigations I recommend.',
            'Please find my work below. I was unsure about the last part, so I explained my reasoning in the final section.',
            'Submitted as requested. I used the template from the lecture and added a short summary at the start.',
        ];
        $feedback = [
            90 => 'Excellent work: clear structure, well-justified controls and good use of sources.',
            75 => 'Good analysis overall. Prioritise the risks more explicitly and justify the likelihood ratings.',
            60 => 'A reasonable attempt. Several findings need more detail, and some mitigations do not match the risk.',
            0 => 'The main requirements are only partly covered. Please come to office hours to go through the feedback.',
        ];

        foreach ($courseAssignments as $assignments) {
            foreach ($assignments as $a => $assignment) {
                foreach ($students as $s => $student) {
                    $enrolled = $student->enrollments()
                        ->where('course_id', $assignment->course_id)
                        ->where('status', 'active')
                        ->exists();
                    // Pattern per student and assignment: about one in five has
                    // not submitted the second assignment yet.
                    $seed = ($s * 7 + $assignment->id * 3) % 10;
                    if (! $enrolled || ($a === 1 && $seed < 2)) {
                        continue;
                    }

                    $submittedAt = now()->subDays(1 + ($seed % 4))->setTime(10 + $seed, 15);
                    DB::table('submissions')->updateOrInsert(
                        ['assignment_id' => $assignment->id, 'student_id' => $student->id, 'attempt_number' => 1],
                        ['content' => $answers[($s + $a) % count($answers)], 'submitted_at' => $submittedAt, 'created_at' => $submittedAt, 'updated_at' => $submittedAt],
                    );
                    $submissionId = DB::table('submissions')
                        ->where('assignment_id', $assignment->id)
                        ->where('student_id', $student->id)
                        ->where('attempt_number', 1)
                        ->value('id');

                    // First assignment: graded and published, except the last
                    // student's, left as a draft for the lecturer to publish.
                    // Second assignment: about one in three graded.
                    $graded = $a === 0 || $seed % 3 === 0;
                    if (! $graded) {
                        continue;
                    }
                    $percent = 52 + (($s * 37 + $assignment->id * 17) % 45);
                    $score = round((float) $assignment->max_score * $percent / 100);
                    $published = ! ($a === 0 && $s === count($students) - 1);
                    $gradedAt = $submittedAt->copy()->addDay();
                    $grader = $seed % 2 === 0 ? $lecturer : $teachingAssistant;
                    $comment = collect($feedback)->first(fn ($text, $min) => $percent >= $min);
                    DB::table('grades')->updateOrInsert(
                        ['submission_id' => $submissionId],
                        [
                            'graded_by' => $grader->id,
                            'score' => $score,
                            'feedback' => $comment,
                            'published_by' => $published ? $lecturer->id : null,
                            'published_at' => $published ? $gradedAt->copy()->addHours(2) : null,
                            'created_at' => $gradedAt,
                            'updated_at' => $gradedAt,
                        ],
                    );
                }
            }
        }
    }

    /**
     * Course materials with real files behind them (PDF handouts, a CSV
     * template, plain-text notes), so downloading works. Each course also has
     * one unpublished draft that only its staff can see. Files go to the same
     * private store as uploads, under fixed names, so re-seeding overwrites
     * them instead of adding copies.
     *
     * @param  list<Course>  $courses
     */
    private function seedMaterials(array $courses, User $lecturer): void
    {
        $materials = [
            'SEC101' => [
                ['Week 1 slides: Introduction to security', 'Lecture slides covering the CIA triad, assets, threats and vulnerabilities.', 'week-1-introduction.pdf', 'pdf', 12, [
                    'Week 1: Introduction to security',
                    'Confidentiality: only authorised people can read the information.',
                    'Integrity: information is accurate and has not been changed without permission.',
                    'Availability: systems and data are there when authorised users need them.',
                    'An asset is anything of value; a threat is what could harm it; a vulnerability is the weakness a threat exploits.',
                    'Risk = likelihood x impact. We reduce risk with controls: preventive, detective and corrective.',
                    'Before next week: read chapter 1 and list three assets of a university.',
                ]],
                ['Risk assessment template', 'Use this template for the Security Risk Assessment assignment.', 'risk-assessment-template.csv', 'csv', 6, [
                    'Asset,Threat,Vulnerability,Likelihood (1-5),Impact (1-5),Risk score,Existing controls,Proposed control,Owner',
                    'Student records database,SQL injection,Unvalidated search input,3,5,15,WAF rules,Parameterised queries,IT services',
                    'Staff email,Phishing,No phishing training,4,4,16,Spam filter,Annual awareness training and MFA,HR and IT',
                    ',,,,,,,,',
                ]],
                ['Reading list', 'Core and optional reading for the module.', 'reading-list.txt', 'txt', 3, [
                    'SEC101 Security Fundamentals: reading list',
                    '',
                    'Core',
                    '- Anderson, R. Security Engineering (3rd edition), chapters 1 to 3.',
                    '- NIST SP 800-30 Rev. 1, Guide for Conducting Risk Assessments.',
                    '',
                    'Optional',
                    '- NCSC, 10 Steps to Cyber Security.',
                    '- OWASP, Threat Modeling Cheat Sheet.',
                ]],
            ],
            'SEC202' => [
                ['OWASP Top 10 summary', 'A two-page summary of the OWASP Top 10 with an example and mitigation for each.', 'owasp-top-10-summary.pdf', 'pdf', 9, [
                    'OWASP Top 10: summary for the OWASP review',
                    'A01 Broken access control: check every request on the server, deny by default.',
                    'A02 Cryptographic failures: TLS everywhere, strong hashing for passwords (bcrypt or Argon2).',
                    'A03 Injection: parameterised queries; never build SQL from user input.',
                    'A04 Insecure design: threat model early, write abuse cases next to use cases.',
                    'A05 Security misconfiguration: hardened defaults, no debug pages in production.',
                    'A07 Identification and authentication failures: MFA, rate limiting, secure sessions.',
                    'For the review, map each finding to one of these categories and give a severity.',
                ]],
                ['Lab 2 instructions: session handling', 'Step-by-step instructions for the session handling lab.', 'lab-2-session-handling.txt', 'txt', 5, [
                    'Lab 2: session handling',
                    '',
                    '1. Sign in to the lab application and open the browser developer tools.',
                    '2. Find the session cookie and note its Secure, HttpOnly and SameSite flags.',
                    '3. Sign out and check that the old session id no longer works.',
                    '4. Write down what an attacker could do if each flag were missing.',
                    '',
                    'Bring your notes to the next lab; we will use them for the Secure Session Design assignment.',
                ]],
            ],
            'SEC240' => [
                ['Secure coding checklist', 'Checklist to use before submitting code for review.', 'secure-coding-checklist.pdf', 'pdf', 7, [
                    'Secure coding checklist',
                    '[ ] All input is validated on the server against an allow list.',
                    '[ ] Database access uses parameterised queries or the ORM.',
                    '[ ] Output is encoded for the context it is shown in (HTML, URL, JavaScript).',
                    '[ ] Secrets are read from configuration, never committed to the repository.',
                    '[ ] Errors are logged on the server; users see a generic message.',
                    '[ ] Every endpoint checks that the user may perform the action.',
                ]],
                ['Code review sample', 'The sample code for the Code Review Report assignment. It contains deliberate flaws.', 'code-review-sample.txt', 'txt', 4, [
                    '// Sample for the Code Review Report. Find and prioritise the security issues.',
                    'function findStudent($db, $request) {',
                    '    $name = $request["name"];',
                    '    $rows = $db->query("SELECT * FROM students WHERE name = \'" . $name . "\'");',
                    '    echo "<h1>Results for " . $name . "</h1>";',
                    '    foreach ($rows as $row) { echo $row["name"] . " " . $row["grade"]; }',
                    '}',
                ]],
            ],
            'SEC260' => [
                ['Network segmentation notes', 'Lecture notes on VLANs, firewalls between zones and least-privilege network design.', 'network-segmentation-notes.pdf', 'pdf', 8, [
                    'Network segmentation',
                    'Split the network into zones by trust level: public, staff, students, servers, management.',
                    'Traffic between zones passes through a firewall with an explicit allow list.',
                    'Management interfaces are only reachable from the management zone.',
                    'Segmentation limits how far an attacker can move after the first compromise.',
                    'For the assignment, draw the zones and list the allowed flows between them.',
                ]],
                ['Incident triage worksheet template', 'Template for recording alerts during the Incident Triage Worksheet assignment.', 'incident-triage-template.csv', 'csv', 2, [
                    'Time,Alert source,Host,Description,Severity,True or false positive,Action taken,Escalated to',
                    '09:14,IDS,web-01,Repeated failed logins from one address,Medium,,,',
                    ',,,,,,,',
                ]],
            ],
        ];
        $drafts = [
            'SEC101' => 'Week 6 slides (draft)', 'SEC202' => 'Lab 3 instructions (draft)',
            'SEC240' => 'Exam revision notes (draft)', 'SEC260' => 'Guest lecture slides (draft)',
        ];

        $disk = app(PrivateFiles::class)->disk();
        foreach ($courses as $course) {
            $items = $materials[$course->code];
            $items[] = [$drafts[$course->code], 'Not published yet: only course staff can see this.', 'draft-notes.txt', 'txt', null, [
                $drafts[$course->code], '', 'Work in progress. Publish this when it is ready for students.',
            ]];
            foreach ($items as [$title, $description, $fileName, $type, $daysAgo, $lines]) {
                $content = $type === 'pdf' ? $this->pdf($lines) : implode("\n", $lines)."\n";
                $path = "materials/{$course->id}/demo-{$fileName}";
                $disk->put($path, $content);
                $createdAt = now()->subDays($daysAgo ?? 0)->setTime(8, 30);
                DB::table('course_materials')->updateOrInsert(
                    ['course_id' => $course->id, 'title' => $title],
                    [
                        'uploaded_by' => $lecturer->id,
                        'description' => $description,
                        'path' => $path,
                        'original_name' => $fileName,
                        'mime_type' => ['pdf' => 'application/pdf', 'csv' => 'text/csv', 'txt' => 'text/plain'][$type],
                        'size' => strlen($content),
                        'published_at' => $daysAgo === null ? null : $createdAt,
                        'created_at' => $createdAt,
                        'updated_at' => $createdAt,
                    ],
                );
            }
        }
    }

    /**
     * A minimal one-page PDF: the first line as a heading, the rest as
     * wrapped paragraphs in Helvetica. Enough for a demo handout.
     *
     * @param  list<string>  $lines
     */
    private function pdf(array $lines): string
    {
        $escape = fn (string $text): string => strtr($text, ['\\' => '\\\\', '(' => '\(', ')' => '\)']);
        $heading = array_shift($lines);
        $stream = "BT\n/F2 20 Tf\n72 740 Td\n(".$escape($heading).") Tj\n/F1 12 Tf\n18 TL\nT*\n";
        foreach ($lines as $line) {
            foreach (explode("\n", wordwrap($line, 85)) as $part) {
                $stream .= '('.$escape($part).") '\n";
            }
            $stream .= "T*\n";
        }
        $stream .= "ET\n";

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer'."\n".'<< /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }

    private function user(
        string $name,
        string $email,
        string $role,
        string $password,
        ?int $universityId = null,
        ?int $departmentId = null,
    ): User {
        return User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make($password),
                'role' => $role,
                'account_status' => 'active',
                'university_id' => $universityId,
                'department_id' => $departmentId,
            ],
        );
    }
}
