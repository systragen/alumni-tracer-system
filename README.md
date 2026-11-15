# 🎓 Alumni Tracer System

A web-based platform for tracking ACLC College alumni, collecting yearly tracer surveys, managing employment records, and generating employment reports.

---

## 📌 Features

### ✅ Core Functionality
- **User Roles**: Admin and Alumni
- **Secure Login & Registration**: password login, plus QR code login
- **Alumni Self-Registration**: admin approves or rejects new accounts
- **Tracer Survey**: yearly survey with employment status and remarks
- **Employment Records**: alumni add and update their jobs
- **Personal QR Code**: each alumnus gets a QR code for login and events
- **Email Notifications**: welcome emails and survey reminders

### ⚙️ Admin Capabilities
- Manage alumni records (add, edit, delete, import from CSV)
- Approve or reject pending registrations
- Manage courses, job postings, and events
- Event attendance with QR check-in (scan from a phone or tablet)
- Reports: employment rate, employed and unemployed lists, survey results
- AI Forecasting powered by Google Gemini
- Audit logs that track key actions
- Database backup download

### 🔐 Security
- Role-based access control
- CSRF protection on forms
- Password hashing and session timeout
- Login lockout after failed attempts
- Prepared statements (PDO) against SQL injection

---

## 💻 Tech Stack

| Technology | Description                                |
|------------|--------------------------------------------|
| PHP 8      | Backend scripting (procedural, PDO)        |
| MySQL      | Database                                   |
| HTML/CSS   | Frontend structure and styling             |
| Bootstrap  | Dropdown and responsive helpers            |
| JavaScript | Modals, QR scanning, charts (Chart.js)     |
| Composer   | PHPMailer and endroid/qr-code              |
| Gemini API | AI-assisted employment forecasting         |
| XAMPP      | Local server (Apache + MySQL)              |

---

## 🚀 Installation & Setup

1. **Clone the repository** into your XAMPP `htdocs` folder:
   ```bash
   git clone https://github.com/systragen/alumni-tracer-system.git
   ```
2. **Install the PHP packages**:
   ```bash
   composer install
   ```
3. **Create the database** in phpMyAdmin (e.g. `alumni_tracer`).
4. **Import** `sql/schema.sql`.
5. **Create `config.php`** in the project root (it is not in the repo for security). It must define:
   - `$pdo` (the PDO database connection)
   - the `avatarHtml()` helper function
   - constants: `DB_NAME`, `SYSTEM_URL`, `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS`, `SMTP_FROM_NAME`, `GEMINI_API_KEY`, `GEMINI_API_URL`
6. **Make sure this folder is writable**:
   - `assets/uploads/profiles/`
7. **Run locally**: open `http://localhost/ALUMNI-TRACER-SYSTEM/` in your browser.

---

## 📁 Project Structure

```
admin/      Admin pages
alumni/     Alumni pages
ajax/       Background requests (QR check-in, scanner links)
assets/     CSS, JS, images, uploads
scripts/    Command-line tools (CSV import, survey reminders)
sql/        Database schema
tests/      Test files
```

---

## 👤 Developer

Developed by elbyte as a capstone project at ACLC College.
---

## 📄 License

This project is developed for educational purposes and is not open-source for redistribution without permission.
