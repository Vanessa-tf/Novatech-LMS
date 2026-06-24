# NovaTech FET College LMS 🎓
### Online Learning Management System for Matric Rewrites

A full-stack Learning Management System (LMS) built for NovaTech FET College, enabling matric rewrite students to study, attend live lessons, and access course materials entirely online. 

**Live Demo:** https://novatechfetcollege.kesug.com/novatech/novatech/
---

## About the Project

NovaTech FET College LMS was designed to give matric rewrite students access to quality education from anywhere. The platform supports the full learning lifecycle from registration and course access to teacher-led content delivery and admin management, all through a web browser.

---

## Features

### Student Portal
- Register and log in securely
- Access assigned courses and study materials
- Attend online lessons and view course content
- Receive automated email notifications on registration

### Teacher Portal
- Log in and manage assigned courses
- Upload and organise course content for students
- Deliver online lessons through the platform

### Content Developer Portal
- Upload and manage learning materials
- Organise content per subject and course

### Admin Dashboard
- Full system access and user management
- Register students, teachers, developers, and other admins
- Automated email delivery of login credentials to new users
- Password reset and account management

### Email System
- Automated welcome emails on account creation
- Role-specific onboarding messages per user type
- Secure temporary password generation and delivery
- Powered by PHPMailer + Gmail SMTP

---

## Tech Stack

| Layer | Technology |
|---|---|
| Frontend | HTML5, CSS3, JavaScript |
| Backend | PHP |
| Database | MySQL |
| Email | PHPMailer + Gmail SMTP |


---

## User Roles

| Role | Access Level |
|---|---|
| Student | Courses, lessons, study materials |
| Teacher | Course management, content delivery |
| Content Developer | Upload and organise learning content |
| Admin | Full system access, user management |

---

## Database

The system uses a relational MySQL database with 55 tables covering:
- User accounts and roles
- Course and subject management
- Learning materials and content
- Session and authentication management
- Email logs and notifications
