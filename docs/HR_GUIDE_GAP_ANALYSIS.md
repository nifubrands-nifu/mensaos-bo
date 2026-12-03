# HR developer guide vs the Back Office today

Compared against "Hospitality HR Platform: Developer Guide". Status is from the code in this repository, not from running it.

| Guide area | Status | Notes |
|---|---|---|
| Staff profile, documents, expiry alerts | Built | Employees, assignments, documents with expiry, compliance page. |
| Organisation hierarchy and chart | Partial | Departments, job titles, sites and assignments exist. No effective-dated reporting lines, no chart view, no headcount budget per position. |
| Rota and scheduling | Built (manual) | Weekly rota, publish, copy week, availability, leave clash and rest-hour warnings. No swaps, open-shift claiming or forecast-based auto-scheduling. |
| Time and attendance | Built, extended now | POS PIN and ZKTeco clock events, offline queue, idempotent ingest, missed-punch queue, corrections with reasons, period locks. Now also shows the clock source and lateness against the rota. No breaks and no geofence. |
| Leave | Built | Types, balances, accrual, requests, approval, rota clash. Staff app requests without HR rights. |
| Payroll, payslips, tips | Built | Runs, pay items, payslips, batches, staff charge deductions. Confirm statutory tables with your accountant. |
| Performance and leaderboards | Partial | Staff app leaderboards from sales, production, counts and hours. No appraisal cycles, goals, 360 or calibration. |
| Recruitment, jobs board, onboarding | Missing | |
| Training, certification, assessments | Partly built | Certificate and test records with expiry and warnings already existed. Now a certificate type can block the rota for the roles that need it, with a grace period, and managers are warned when a lapsed one still has shifts ahead. Not yet: course catalogue, e-learning, quizzes and assessments, classroom sessions. |
| Disciplinary and grievance | Missing | Charge-backs exist as deductions, but there is no case engine. |
| Tasks, checklists | Built (7A, first part) | Templates make daily tasks for whoever is on the published rota (each person, or one shared task), one-off tasks, steps ticked in the Staff app, supervisor close or send back with a reason, overdue alerts to managers, on-time and sent-back figures. Photo evidence (private storage, required per template), spot-check inspection forms with random sampling, pass marks, scores by person (shown after 3), failed inspections send work back. Not yet: QR or NFC rounds, guest feedback by zone, a combined cleaner scorecard with the guide's weights, sub-task dependencies, escalation beyond the manager. |
| SOP library and acknowledgements | Built (7B) | Versions, publish, archive, who must read by job title and site, acknowledgement per version, review dates, Staff app reader. Not yet: photos or video in procedures, quizzes, Swahili and English versions side by side, linking an SOP to a task step or incident. |
| Forms and approval workflows | Missing | Leave and expense approvals are built in; there is no form builder. |
| HR dashboards and reports | Partial | Timesheets, labour vs sales, owner app people tab. |

## Suggested order (guide section 11, adjusted for what exists)

1. ~~Tasks and checklists with the rota~~ (done, see above). Next on this strand: QR or NFC rounds and a combined scorecard for cleaners and stewards.
2. ~~Training certificates blocking the rota, and SOPs~~ (done). Next on this strand: courses and quizzes, and linking an SOP to a task step.
3. **Disciplinary and grievance cases** (6), linked to stock variance and POS voids but never creating a sanction automatically.
4. **Appraisals and goals** (7), reusing the staff app leaderboard figures as measured KPIs.
5. **Recruitment and onboarding** (4) and **shift swaps and open shifts** (rota).
