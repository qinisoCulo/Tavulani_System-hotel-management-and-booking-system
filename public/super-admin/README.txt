STAYEASE SUPER ADMIN STARTER PACKAGE
====================================

INSTALLATION
1. Extract the ZIP.
2. Copy the included "super-admin" folder into:
   C:\xampp\htdocs\hotel-booking\public\
   Final path should be:
   C:\xampp\htdocs\hotel-booking\public\super-admin\
3. Your existing app/bootstrap.php should remain at:
   C:\xampp\htdocs\hotel-booking\app\bootstrap.php
4. Sign in using an existing active account whose users.role is "super_admin".
5. Open:
   http://localhost/hotel-booking/public/super-admin/dashboard.php

IMPORTANT
- This package does not alter or import database tables.
- It uses the existing bootstrap.php, PDO connection ($pdo), and login session keys:
  user_id, user_name, user_email, user_role.
- Pages inspect the existing database schema and adapt to available columns.
- Subscription plans and support tickets are shown as not configured if corresponding
  tables are absent. This package deliberately does not invent table names or silently
  create a billing system.
- Review the app's session configuration and test on a backup/local copy before using
  administrative actions on real data.
- Admin actions are CSRF-protected. The available status actions are restricted to
  status columns and values found in the current table schema.
