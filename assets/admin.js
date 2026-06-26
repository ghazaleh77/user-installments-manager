// assets/admin.js - نسخه نهایی با نمایش تاریخ شمسی
jQuery(document).ready(function($) {
    console.log('🚀 UIM Admin.js loaded');

    // تابع تبدیل میلادی به شمسی
    function gregorianToJalali(g_y, g_m, g_d) {
        var g_days_in_month = [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        var j_days_in_month = [31, 31, 31, 31, 31, 31, 30, 30, 30, 30, 30, 29];
        
        g_y = parseInt(g_y);
        g_m = parseInt(g_m);
        g_d = parseInt(g_d);
        
        var gy = g_y - 1600;
        var gm = g_m - 1;
        var gd = g_d - 1;
        
        var g_day_no = 365 * gy + Math.floor((gy + 3) / 4) - Math.floor((gy + 99) / 100) + Math.floor((gy + 399) / 400);
        
        for (var i = 0; i < gm; ++i)
            g_day_no += g_days_in_month[i];
        if (gm > 1 && ((gy % 4 == 0 && gy % 100 != 0) || (gy % 400 == 0)))
            g_day_no++;
        g_day_no += gd;
        
        var j_day_no = g_day_no - 79;
        var j_np = Math.floor(j_day_no / 12053);
        j_day_no %= 12053;
        
        var jy = 979 + 33 * j_np + 4 * Math.floor(j_day_no / 1461);
        j_day_no %= 1461;
        
        if (j_day_no >= 366) {
            jy += Math.floor((j_day_no - 1) / 365);
            j_day_no = (j_day_no - 1) % 365;
        }
        
        var j = 0;
        for (var i = 0; i < 11 && j_day_no >= j_days_in_month[i]; ++i) {
            j_day_no -= j_days_in_month[i];
            j++;
        }
        var jm = j + 1;
        var jd = j_day_no + 1;
        
        return [jy, jm, jd];
    }

    // تابع فرمت کردن تاریخ شمسی
    function formatJalaliDate(jy, jm, jd) {
        return jy + '/' + String(jm).padStart(2, '0') + '/' + String(jd).padStart(2, '0');
    }

    // تنظیم jb-date-input با نمایش خودکار تاریخ شمسی
    function setupDateInput() {
        const dateInput = document.querySelector('jb-date-input[name="due_date"]');
        const displayDiv = document.getElementById('selected-date-display');
        
        if (dateInput && displayDiv) {
            console.log('✅ Date input found:', dateInput);
            console.log('✅ Display div found:', displayDiv);

            // تابع به‌روزرسانی نمایش تاریخ
            function updateDateDisplay() {
                const value = dateInput.value;
                console.log('📅 Current value:', value);

                if (value) {
                    try {
                        // تبدیل ISO به تاریخ میلادی
                        const date = new Date(value);
                        const g_y = date.getFullYear();
                        const g_m = date.getMonth() + 1;
                        const g_d = date.getDate();

                        console.log('📆 Gregorian:', g_y, g_m, g_d);

                        // تبدیل به شمسی
                        const [j_y, j_m, j_d] = gregorianToJalali(g_y, g_m, g_d);
                        const jalaliDate = formatJalaliDate(j_y, j_m, j_d);

                        console.log('📅 Jalali:', jalaliDate);

                        // نمایش تاریخ شمسی
                        displayDiv.innerHTML = '<strong>📅 تاریخ انتخابی:</strong> ' + jalaliDate;
                        displayDiv.style.display = 'block';
                    } catch (e) {
                        console.error('❌ Error converting date:', e);
                        displayDiv.innerHTML = '<span style="color: #dc3232;">خطا در تبدیل تاریخ</span>';
                        displayDiv.style.display = 'block';
                    }
                } else {
                    displayDiv.style.display = 'none';
                }
            }

            // رویداد تغییر تاریخ
            dateInput.addEventListener('change', function(e) {
                console.log('📅 تاریخ تغییر کرد');
                updateDateDisplay();
            });

            // رویداد input (هنگام تایپ)
            dateInput.addEventListener('input', function(e) {
                console.log('⌨️ در حال تایپ...');
                updateDateDisplay();
            });

            // چک کردن مقدار اولیه
            if (dateInput.value) {
                console.log('📅 مقدار اولیه موجود است');
                updateDateDisplay();
            }
        } else {
            console.warn('⚠️ Date input or display div NOT found');
        }
    }

    // اجرای تنظیمات بعد از لود کامل صفحه
    setTimeout(setupDateInput, 100);

    // افزودن قسط
    $('#add-installment-form').on('submit', function(e) {
        e.preventDefault();
        console.log('📝 Form submitted');

        // دریافت مقدار از jb-date-input
        const dateInput = document.querySelector('jb-date-input[name="due_date"]');
        const dueDate = dateInput ? dateInput.value : '';

        console.log('📅 Due date value:', dueDate);

        if (!dueDate) {
            alert('لطفاً تاریخ سررسید را انتخاب کنید');
            return;
        }

        var formData = new FormData(this);
        formData.append('action', 'add_installment');
        formData.append('nonce', uimAjax.nonce);
        formData.append('due_date', dueDate);

        // لاگ برای دیباگ
        console.log('📤 Sending data:');
        for (let pair of formData.entries()) {
            console.log('  ', pair[0] + ':', pair[1]);
        }

        // نمایش لودینگ
        const submitBtn = $('#submit-installment');
        const originalText = submitBtn.html();
        submitBtn.html('<span class="dashicons dashicons-update dashicons-spin"></span> در حال ارسال...').prop('disabled', true);

        $.ajax({
            url: uimAjax.ajax_url,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function(response) {
                console.log('✅ Response:', response);

                if (response.success) {
                    $('#uim-message')
                        .removeClass('error')
                        .addClass('success')
                        .html('✓ ' + response.data.message)
                        .show();

                    // ریست فرم
                    document.getElementById('add-installment-form').reset();
                    if (dateInput) {
                        dateInput.value = '';
                        document.getElementById('selected-date-display').style.display = 'none';
                    }

                    // رفرش صفحه بعد از 1.5 ثانیه
                    setTimeout(() => location.reload(), 1500);
                } else {
                    $('#uim-message')
                        .removeClass('success')
                        .addClass('error')
                        .html('✗ خطا: ' + response.data)
                        .show();
                }
            },
            error: function(xhr, status, error) {
                console.error('❌ AJAX Error:', error);
                console.error('Response:', xhr.responseText);

                $('#uim-message')
                    .removeClass('success')
                    .addClass('error')
                    .html('✗ خطای ارتباط با سرور')
                    .show();
            },
            complete: function() {
                submitBtn.html(originalText).prop('disabled', false);
            }
        });
    });

    // حذف قسط
    $('.delete-installment').on('click', function(e) {
        e.preventDefault();

        if (!confirm('آیا از حذف این قسط اطمینان دارید؟')) {
            return;
        }

        var id = $(this).data('id');
        var $row = $(this).closest('tr');

        $.ajax({
            url: uimAjax.ajax_url,
            type: 'POST',
            data: {
                action: 'delete_installment',
                nonce: uimAjax.nonce,
                id: id
            },
            success: function(response) {
                if (response.success) {
                    $row.fadeOut(300, function() {
                        $(this).remove();
                    });
                } else {
                    alert('خطا: ' + response.data);
                }
            }
        });
    });

    // علامت‌گذاری به عنوان پرداخت شده
    var currentInstallmentId = null;

    $('.mark-paid').on('click', function() {
        currentInstallmentId = $(this).data('id');
        $('#payment-info-modal').fadeIn();
        $('#payment-info-text').focus();
    });

    $('#cancel-payment-info').on('click', function() {
        $('#payment-info-modal').fadeOut();
        $('#payment-info-text').val('');
    });

    $('#save-payment-info').on('click', function() {
        var paymentInfo = $('#payment-info-text').val();

        $.ajax({
            url: uimAjax.ajax_url,
            type: 'POST',
            data: {
                action: 'mark_as_paid',
                nonce: uimAjax.nonce,
                id: currentInstallmentId,
                payment_info: paymentInfo
            },
            success: function(response) {
                if (response.success) {
                    alert('✓ ' + response.data);
                    location.reload();
                } else {
                    alert('✗ خطا: ' + response.data);
                }
            }
        });

        $('#payment-info-modal').fadeOut();
    });
});
