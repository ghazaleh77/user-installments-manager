<?php
// templates/user-view.php
if (!defined('ABSPATH')) exit;
?>

<div class="uim-user-installments" style="direction: rtl; text-align: right;">
    <h2 style="font-family: Tahoma, Arial, sans-serif;">اقساط من</h2>

    <?php if (empty($installments)): ?>
        <div style="background: #fff3cd; border: 1px solid #ffeaa7; padding: 15px; border-radius: 5px; margin: 20px 0;">
            <p style="margin: 0; color: #856404;">📋 هیچ قسطی برای شما ثبت نشده است.</p>
        </div>
    <?php else: ?>
        <div style="overflow-x: auto; margin-top: 20px;">
            <table class="uim-table" style="width: 100%; border-collapse: collapse; background: white; box-shadow: 0 2px 4px rgba(0,0,0,0.1);">
                <thead>
                    <tr style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white;">
                        <th style="padding: 15px; text-align: center; border: 1px solid #ddd;">ردیف</th>
                        <th style="padding: 15px; text-align: right; border: 1px solid #ddd;">عنوان</th>
                        <th style="padding: 15px; text-align: center; border: 1px solid #ddd;">مبلغ</th>
                        <th style="padding: 15px; text-align: center; border: 1px solid #ddd;">تاریخ سررسید</th>
                        <th style="padding: 15px; text-align: center; border: 1px solid #ddd;">وضعیت</th>
                        <th style="padding: 15px; text-align: center; border: 1px solid #ddd;">پرداخت</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($installments as $index => $installment): ?>
                        <?php
                        // تبدیل تاریخ به شمسی
                        $jalali_date = '';
                        $gregorian_date = $installment->due_date;
                        
                        // استفاده از متد کلاس (اگر موجود باشد)
                        if (method_exists($this, 'gregorian_to_jalali')) {
                            $jalali_date = $this->gregorian_to_jalali($gregorian_date);
                        }
                        // یا استفاده از افزونه‌های شمسی
                        elseif (function_exists('parsidate')) {
                            $timestamp = strtotime($gregorian_date);
                            $jalali_date = parsidate('Y/m/d', $timestamp, 'eng');
                        }
                        elseif (function_exists('jdate')) {
                            $timestamp = strtotime($gregorian_date);
                            $jalali_date = jdate('Y/m/d', $timestamp);
                        }
                        // در غیر این صورت نمایش میلادی
                        else {
                            $jalali_date = $gregorian_date;
                        }
                        ?>
                        <tr style="border-bottom: 1px solid #eee; transition: background 0.3s;">
                            <td style="padding: 12px; text-align: center; border: 1px solid #ddd; font-weight: bold;">
                                <?php echo $index + 1; ?>
                            </td>
                            
                            <td style="padding: 12px; text-align: right; border: 1px solid #ddd;">
                                <strong style="color: #2c3e50; font-size: 15px;">
                                    <?php echo esc_html($installment->title); ?>
                                </strong>
                            </td>
                            
                            <td style="padding: 12px; text-align: center; border: 1px solid #ddd; direction: ltr;">
                                <span style="font-size: 16px; font-weight: bold; color: #e74c3c;">
                                    <?php echo number_format($installment->amount, 0); ?>
                                </span>
                                <small style="color: #7f8c8d; display: block; margin-top: 3px;">تومان</small>
                            </td>
                            
                            <td style="padding: 12px; text-align: center; border: 1px solid #ddd;">
                                <div style="background: #f8f9fa; padding: 8px; border-radius: 5px; display: inline-block;">
                                    <strong style="color: #2271b1; font-size: 15px; display: block;">
                                        📅 <?php echo esc_html($jalali_date); ?>
                                    </strong>
                                    <small style="color: #999; font-size: 11px; margin-top: 3px; display: block;">
                                        میلادی: <?php echo esc_html($gregorian_date); ?>
                                    </small>
                                </div>
                            </td>
                            
                            <td style="padding: 12px; text-align: center; border: 1px solid #ddd;">
                                <?php if ($installment->status === 'paid'): ?>
                                    <span style="background: #d4edda; color: #155724; padding: 8px 15px; border-radius: 20px; font-weight: bold; display: inline-block;">
                                        ✓ پرداخت شده
                                    </span>
                                <?php else: ?>
                                    <span style="background: #fff3cd; color: #856404; padding: 8px 15px; border-radius: 20px; font-weight: bold; display: inline-block;">
                                        ● در انتظار پرداخت
                                    </span>
                                <?php endif; ?>
                            </td>
                            
                            <td style="padding: 12px; text-align: center; border: 1px solid #ddd;">
                                <?php if ($installment->status !== 'paid'): ?>
                                    <a href="<?php echo esc_url(add_query_arg(array(
                                        'uim_payment' => 'init',
                                        'installment_id' => $installment->id
                                    ), home_url())); ?>" 
                                    class="uim-pay-button" 
                                    style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); 
                                           color: white; 
                                           padding: 10px 20px; 
                                           text-decoration: none; 
                                           border-radius: 25px; 
                                           display: inline-block;
                                           font-weight: bold;
                                           transition: all 0.3s;
                                           box-shadow: 0 2px 5px rgba(0,0,0,0.2);">
                                        💳 پرداخت آنلاین
                                    </a>
                                <?php else: ?>
                                    <span style="color: #95a5a6;">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        
        <!-- آمار کلی -->
        <div style="margin-top: 30px; display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px;">
            <?php
            $total_amount = 0;
            $paid_amount = 0;
            $pending_count = 0;
            
            foreach ($installments as $inst) {
                $total_amount += $inst->amount;
                if ($inst->status === 'paid') {
                    $paid_amount += $inst->amount;
                } else {
                    $pending_count++;
                }
            }
            $remaining = $total_amount - $paid_amount;
            ?>
            
            <div style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 20px; border-radius: 10px; text-align: center; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                <div style="font-size: 14px; opacity: 0.9; margin-bottom: 5px;">کل اقساط</div>
                <div style="font-size: 24px; font-weight: bold;"><?php echo count($installments); ?> قسط</div>
            </div>
            
            <div style="background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%); color: white; padding: 20px; border-radius: 10px; text-align: center; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                <div style="font-size: 14px; opacity: 0.9; margin-bottom: 5px;">مجموع مبلغ</div>
                <div style="font-size: 20px; font-weight: bold; direction: ltr;"><?php echo number_format($total_amount, 0); ?> تومان</div>
            </div>
            
            <div style="background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%); color: white; padding: 20px; border-radius: 10px; text-align: center; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                <div style="font-size: 14px; opacity: 0.9; margin-bottom: 5px;">پرداخت شده</div>
                <div style="font-size: 20px; font-weight: bold; direction: ltr;"><?php echo number_format($paid_amount, 0); ?> تومان</div>
            </div>
            
            <div style="background: linear-gradient(135deg, #fa709a 0%, #fee140 100%); color: white; padding: 20px; border-radius: 10px; text-align: center; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                <div style="font-size: 14px; opacity: 0.9; margin-bottom: 5px;">باقیمانده</div>
                <div style="font-size: 20px; font-weight: bold; direction: ltr;"><?php echo number_format($remaining, 0); ?> تومان</div>
            </div>
        </div>
    <?php endif; ?>
</div>

<style>
/* افکت hover برای ردیف‌های جدول */
.uim-user-installments tbody tr:hover {
    background-color: #f8f9fa !important;
    transform: scale(1.01);
}

/* افکت hover برای دکمه پرداخت */
.uim-pay-button:hover {
    transform: translateY(-2px);
    box-shadow: 0 4px 8px rgba(0,0,0,0.3) !important;
    opacity: 0.9;
}

/* ریسپانسیو */
@media (max-width: 768px) {
    .uim-table {
        font-size: 12px;
    }
    
    .uim-table th,
    .uim-table td {
        padding: 8px !important;
    }
}
</style>
