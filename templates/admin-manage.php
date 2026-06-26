<?php
// templates/admin-manage.php
if (!defined('ABSPATH')) exit;
?>

<div class="wrap" id="uim-admin-page">
    <h1>مدیریت اقساط - <?php echo esc_html($user->display_name); ?></h1>
    
    <div class="uim-form-container">
        <h2>افزودن قسط جدید</h2>
        <form id="add-installment-form">
            <input type="hidden" name="user_id" value="<?php echo esc_attr($user_id); ?>">
            
            <table class="form-table">
                <tr>
                    <th><label>عنوان قسط</label></th>
                    <td><input type="text" name="title" class="regular-text" required></td>
                </tr>
                <tr>
                    <th><label>مبلغ (تومان)</label></th>
                    <td><input type="number" name="amount" class="regular-text" step="0.01" required></td>
                </tr>
                <tr>
                    <th><label>تاریخ سررسید</label></th>
                    <td><input type="text" name="due_date" class="regular-text datepicker" required placeholder="YYYY-MM-DD"></td>
                </tr>
            </table>
            
            <p class="submit">
                <button type="submit" class="button button-primary">افزودن قسط</button>
            </p>
        </form>
    </div>
    
    <div class="uim-installments-list">
        <h2>لیست اقساط</h2>
        
        <?php if (empty($installments)): ?>
            <p>هیچ قسطی ثبت نشده است.</p>
        <?php else: ?>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>ردیف</th>
                        <th>عنوان</th>
                        <th>مبلغ</th>
                        <th>تاریخ سررسید</th>
                        <th>وضعیت</th>
                        <th>اطلاعات پرداخت</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($installments as $index => $installment): ?>
                        <tr data-id="<?php echo esc_attr($installment->id); ?>">
                            <td><?php echo $index + 1; ?></td>
                            <td><?php echo esc_html($installment->title); ?></td>
                            <td><?php echo number_format($installment->amount, 0); ?> تومان</td>
                            <td><?php echo esc_html($installment->due_date); ?></td>
                            <td>
                                <?php if ($installment->status === 'paid'): ?>
                                    <span class="uim-status-paid">پرداخت شده</span>
                                <?php else: ?>
                                    <span class="uim-status-pending">در انتظار پرداخت</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($installment->payment_info): ?>
                                    <div class="payment-info"><?php echo nl2br(esc_html($installment->payment_info)); ?></div>
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($installment->status !== 'paid'): ?>
                                    <button class="button mark-paid" data-id="<?php echo esc_attr($installment->id); ?>">
                                        علامت به عنوان پرداخت شده
                                    </button>
                                <?php endif; ?>
                                <button class="button delete-installment" data-id="<?php echo esc_attr($installment->id); ?>">
                                    حذف
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<div id="payment-info-modal" style="display:none;">
    <div class="modal-content">
        <h3>اطلاعات پرداخت</h3>
        <textarea id="payment-info-text" rows="4" style="width:100%;"></textarea>
        <p>
            <button id="save-payment-info" class="button button-primary">ذخیره</button>
            <button id="cancel-payment-info" class="button">انصراف</button>
        </p>
    </div>
</div>
