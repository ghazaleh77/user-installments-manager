# User Installments Manager (WordPress Plugin)

A custom WordPress plugin developed for **Maktab Sharif** to manage user installment payments.  
This plugin allows admins to define installment plans, track due dates and payments, and let users see their payment schedule from their panel.

> Developed by: **Ghazaleh Ghasemzadeh**

---

## 🔧 Features

- Create and manage **installment plans** for users
- Define **down payment**, number of installments, and due dates
- Store all data in custom database tables
- Show installment information in **user dashboard**
- Mark installments as **paid / unpaid**
- Admin view for tracking:
  - User
  - Installment amount
  - Due date
  - Payment status
- Designed to be extendable for SMS / payment gateway integration

---

## 🏗️ Technology

- **Language:** PHP
- **Platform:** WordPress
- Custom plugin structure (no page builder dependency)
- Uses WordPress APIs for:
  - Database operations (`$wpdb`)
  - Admin menu & settings pages
  - User meta / custom tables

---

## 📦 Installation

1. Download the plugin folder `user-installments-manager`.
2. Compress it as a `.zip` file (if needed).
3. From WordPress admin panel go to:  
   **Plugins → Add New → Upload Plugin**
4. Upload the `.zip` file and click **Install Now**.
5. Activate **User Installments Manager** from the plugins list.

---

## ⚙️ Configuration

After activation:

1. Go to the plugin menu in **WordPress admin**.
2. Create a new installment plan:
   - Select user
   - Define total amount
   - Set down payment (if any)
   - Set number of installments and due dates
3. Save the plan.

The user will now see their installment details in their dashboard (custom page created by the plugin).

---

## 👤 User Dashboard

The plugin can show:

- List of installments
- Amount per installment
- Due date
- Payment status (Paid / Unpaid)

This section can be embedded as a shortcode or via a custom page (depending on your theme and setup).

---

## 🚀 Future Improvements (Ideas)

- Integration with **payment gateways**
- Automatic **SMS / email reminders** before due dates
- Export installments as **Excel / CSV**
- Filters by date, status, and user

---

## 📝 License

This plugin was developed specifically for **Maktab Sharif**.  
You can adapt or extend it for your own projects if you have access to the source.
