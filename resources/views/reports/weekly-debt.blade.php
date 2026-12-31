<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>تقرير الأقساط المجدولة الأسبوعي</title>
    <style>
        body {
            font-family: 'xbriyaz', sans-serif;
            direction: rtl;
            font-size: 10pt;
            color: #0f172a;
        }

        table { width: 100%; border-collapse: collapse; }

        .header { background-color: #1e293b; }
        .header td { vertical-align: middle; padding: 5mm; color: #ffffff; }
        .header td.logo { background-color: #ffffff; text-align: center; padding: 2mm; border: 0.3mm solid #1e293b; }
        .accent td { background-color: #ea580c; height: 1.2mm; font-size: 1pt; padding: 0; }
        .report-title { font-size: 19pt; font-weight: bold; color: #ffffff; }
        .report-company { font-size: 12pt; font-weight: bold; color: #fdba74; }
        .report-meta { font-size: 10pt; color: #cbd5e1; }

        .cards { margin-top: 5mm; }
        .cards td.gap { width: 2%; }
        .cards td.card {
            width: 23.5%;
            text-align: center;
            padding: 3mm 1mm;
            background-color: #f8fafc;
            border-top: 1.2mm solid #94a3b8;
        }
        .cards td.card-total { background-color: #1e293b; border-top-color: #ea580c; }
        .label { font-size: 10pt; color: #475569; }
        .value { font-size: 14pt; font-weight: bold; color: #0f172a; }
        .hint { font-size: 8.5pt; color: #64748b; }

        .distribution { margin-top: 3mm; }
        .distribution td { height: 3.5mm; font-size: 1pt; padding: 0; border-left: 0.7mm solid #ffffff; }

        .highlights { margin-top: 4mm; background-color: #fff7ed; }
        .highlights td { font-size: 10.5pt; padding: 1.2mm 4mm; }
        .highlights td.first { padding-top: 3mm; }
        .highlights td.last { padding-bottom: 3mm; }
        .bullet { color: #ea580c; font-weight: bold; }

        .section-title { font-size: 13pt; font-weight: bold; margin-top: 7mm; margin-bottom: 2.5mm; padding-right: 3mm; border-right: 1.2mm solid #ea580c; }
        .section-note { font-size: 9pt; font-weight: normal; color: #475569; }

        .data th {
            background-color: #1e293b;
            color: #ffffff;
            font-size: 9.5pt;
            font-weight: bold;
            padding: 2.2mm 1.5mm;
            text-align: center;
        }
        .data td {
            font-size: 10pt;
            padding: 2mm 1.5mm;
            border-bottom: 0.2mm solid #cbd5e1;
            text-align: center;
            vertical-align: middle;
        }
        .data tr { page-break-inside: avoid; }
        .data tr.alt td { background-color: #f8fafc; }
        .data th.name, .data td.name { text-align: right; }
        .data td.name { font-weight: bold; }
        .phone { font-size: 8.5pt; font-weight: normal; color: #64748b; }
        .data td.money { font-size: 9.5pt; padding-left: 0.8mm; padding-right: 0.8mm; white-space: nowrap; }
        .data td.total { font-weight: bold; }
        .data tr.grand td {
            background-color: #e2e8f0;
            font-weight: bold;
            border-top: 0.5mm solid #1e293b;
            border-bottom: none;
        }

        .overdue { color: #b91c1c; font-weight: bold; }
        .due-soon { color: #b45309; font-weight: bold; }
        .data td.status-overdue, .data tr.alt td.status-overdue { background-color: #fdecec; }
        .data td.status-soon, .data tr.alt td.status-soon { background-color: #fef5e4; }
        .rep-note { font-size: 8.5pt; font-weight: normal; color: #b45309; }
        .muted { color: #94a3b8; }

        .empty { padding: 8mm; text-align: center; border: 0.3mm solid #cbd5e1; color: #475569; }

        .footer td { font-size: 8.5pt; color: #64748b; border-top: 0.2mm solid #cbd5e1; padding-top: 1.5mm; }
    </style>
</head>
<body>
    @php
        // الكسور تظهر عند وجودها فقط، والصفر يُعرض شرطة حتى تبرز المبالغ الفعلية
        $money = function ($value) {
            $value = round((float) $value, 2);
            if (abs($value) < 0.01) {
                return '-';
            }

            return number_format($value, fmod($value, 1) == 0.0 ? 0 : 2);
        };

        // الشرطة المائلة تحفظ ترتيب التاريخ داخل النص العربي بخلاف الشرطة العادية التي تعكسه
        $date = fn (?string $value) => $value ? str_replace('-', '/', $value) : '-';

        $weekAmount = fn (array $row) => $row['due_today_amount'] + $row['due_this_week_amount'];

        $daysText = fn (int $days) => match (true) {
            $days === 1  => 'يوم',
            $days === 2  => 'يومين',
            $days <= 10  => $days . ' أيام',
            default      => $days . ' يوماً',
        };

        $dueStatus = fn (int $days) => match (true) {
            $days < 0   => 'متأخر ' . $daysText(abs($days)),
            $days === 0 => 'اليوم',
            $days === 1 => 'غداً',
            default     => 'بعد ' . $daysText($days),
        };

        $share = function ($value) use ($totals) {
            $percent = $totals['total_scheduled_debt'] > 0 ? $value / $totals['total_scheduled_debt'] * 100 : 0;

            return $value > 0 && $percent < 1 ? 'أقل من 1%' : round($percent) . '%';
        };

        $segments = [
            ['label' => 'متأخرات', 'amount' => $totals['overdue_amount'], 'count' => $highlights['overdue_count'], 'color' => '#c62828'],
            ['label' => 'اليوم وخلال 7 أيام', 'amount' => $weekAmount($totals), 'count' => $highlights['week_count'], 'color' => '#f59e0b'],
            ['label' => 'أقساط لاحقة', 'amount' => $totals['future_amount'], 'count' => $highlights['future_count'], 'color' => '#2563a8'],
        ];

        $highlightLines = [[
            'text'  => 'المطلوب تحصيله حتى ' . $date($weekEnd) . ' (عدد العملاء: ' . $highlights['due_customers_count'] . '):',
            'value' => $money($totals['overdue_amount'] + $weekAmount($totals)) . ' جنيه',
        ]];
        $oldest = $highlights['oldest_overdue'];
        $highlightLines[] = $oldest
            ? ['text' => 'أقدم قسط متأخر: ' . $oldest['customer_name'] . '،', 'value' => $dueStatus($oldest['days_until_due']) . ' بمبلغ ' . $money($oldest['remaining_amount']) . ' جنيه']
            : ['text' => 'المتأخرات:', 'value' => 'لا توجد أقساط متأخرة'];
        if ($highlights['top_five_share'] !== null) {
            $highlightLines[] = ['text' => 'أعلى 5 عملاء مديونية يمثلون من الإجمالي:', 'value' => $highlights['top_five_share'] . '%'];
        }
        if ($highlights['pending_rep_amount'] > 0) {
            $highlightLines[] = ['text' => 'تحصيلات مناديب بانتظار الاعتماد (لم تُخصم من أرقام التقرير):', 'value' => $money($highlights['pending_rep_amount']) . ' جنيه'];
        }
    @endphp

    <htmlpagefooter name="reportFooter">
        <table class="footer">
            <tr>
                <td style="width: 60%; text-align: right;">{{ $companyName }} - صدر في {{ $date($issuedAt) }}</td>
                <td style="width: 40%; text-align: left;">صفحة {PAGENO} من {nbpg}</td>
            </tr>
        </table>
    </htmlpagefooter>
    <sethtmlpagefooter name="reportFooter" value="on" />

    <table class="header">
        <tr>
            <td style="text-align: right;">
                <span class="report-title">تقرير الأقساط المجدولة الأسبوعي</span><br>
                <span class="report-company">{{ $companyName }}</span><br>
                <span class="report-meta">الفترة من {{ $date($reportDate) }} إلى {{ $date($weekEnd) }}</span>
            </td>
            @if($logoPath)
                <td class="logo" style="width: 20%;">
                    <img src="{{ $logoPath }}" style="max-height: 20mm; max-width: 34mm;" alt="">
                </td>
            @endif
        </tr>
    </table>
    <table class="accent"><tr><td>&nbsp;</td></tr></table>

    <table class="cards">
        <tr>
            @foreach($segments as $segment)
                <td class="card" style="border-top-color: {{ $segment['color'] }};">
                    <span class="label">{{ $segment['label'] }}</span><br>
                    <span class="value">{{ $money($segment['amount']) }}</span><br>
                    <span class="hint">عدد الأقساط: {{ $segment['count'] }} ({{ $share($segment['amount']) }})</span>
                </td>
                <td class="gap"></td>
            @endforeach
            <td class="card card-total">
                <span class="label" style="color: #cbd5e1;">إجمالي الأقساط المفتوحة</span><br>
                <span class="value" style="color: #ffffff;">{{ $money($totals['total_scheduled_debt']) }}</span><br>
                <span class="hint" style="color: #cbd5e1;">عدد الأقساط: {{ $highlights['installments_count'] }}</span>
            </td>
        </tr>
    </table>

    @if($totals['total_scheduled_debt'] > 0)
        {{-- شريط توزيع المديونية بألوان البطاقات أعلاه، وعرض كل جزء بنسبته من الإجمالي --}}
        <table class="distribution">
            <tr>
                @foreach($segments as $segment)
                    @if($segment['amount'] > 0)
                        <td style="width: {{ round($segment['amount'] / $totals['total_scheduled_debt'] * 100, 2) }}%; background-color: {{ $segment['color'] }};">&nbsp;</td>
                    @endif
                @endforeach
            </tr>
        </table>

        <table class="highlights">
            @foreach($highlightLines as $line)
                <tr>
                    <td class="{{ $loop->first ? 'first' : '' }} {{ $loop->last ? 'last' : '' }}"><span class="bullet">•</span> {{ $line['text'] }} <b>{{ $line['value'] }}</b></td>
                </tr>
            @endforeach
        </table>
    @endif

    @if(count($customers) === 0)
        <div class="section-title">لا توجد أقساط مفتوحة</div>
        <div class="empty">لا توجد أقساط مفتوحة على العملاء في تاريخ هذا التقرير.</div>
    @else
        <div class="section-title">
            المديونية حسب العميل
            <span class="section-note">(عدد العملاء: {{ $totals['customers_count'] }} - المبالغ بالجنيه)</span>
        </div>

        <table class="data">
            <thead>
                <tr>
                    <th style="width: 5%;">#</th>
                    <th style="width: 23%;" class="name">العميل</th>
                    <th style="width: 15%;">متأخرات</th>
                    <th style="width: 15%;">خلال 7 أيام</th>
                    <th style="width: 15%;">لاحقة</th>
                    <th style="width: 15%;">الإجمالي</th>
                    <th style="width: 12%;">أقرب استحقاق</th>
                </tr>
            </thead>
            <tbody>
                @foreach($customers as $customer)
                    <tr class="{{ $loop->even ? 'alt' : '' }}">
                        <td class="muted">{{ $loop->iteration }}</td>
                        <td class="name">
                            {{ $customer['customer_name'] }}
                            @if($customer['customer_phone'])
                                <br><span class="phone">{{ $customer['customer_phone'] }}</span>
                            @endif
                        </td>
                        <td class="money {{ $customer['overdue_amount'] > 0 ? 'overdue' : 'muted' }}">{{ $money($customer['overdue_amount']) }}</td>
                        <td class="money {{ $weekAmount($customer) > 0 ? 'due-soon' : 'muted' }}">{{ $money($weekAmount($customer)) }}</td>
                        <td class="money {{ $customer['future_amount'] > 0 ? '' : 'muted' }}">{{ $money($customer['future_amount']) }}</td>
                        <td class="money total">{{ $money($customer['total_scheduled_debt']) }}</td>
                        <td>{{ $date($customer['next_due_date']) }}</td>
                    </tr>
                @endforeach
                <tr class="grand">
                    <td colspan="2" class="name">الإجمالي</td>
                    <td class="money">{{ $money($totals['overdue_amount']) }}</td>
                    <td class="money">{{ $money($weekAmount($totals)) }}</td>
                    <td class="money">{{ $money($totals['future_amount']) }}</td>
                    <td class="money">{{ $money($totals['total_scheduled_debt']) }}</td>
                    <td></td>
                </tr>
            </tbody>
        </table>

        <div class="section-title">
            المطلوب تحصيله هذا الأسبوع
            <span class="section-note">(المتأخر والمستحق حتى {{ $date($weekEnd) }} - المبالغ بالجنيه)</span>
        </div>

        @if(count($dueInstallments) === 0)
            <div class="empty">لا توجد أقساط متأخرة أو مستحقة خلال هذه الفترة.</div>
        @else
            <table class="data">
                <thead>
                    <tr>
                        <th style="width: 5%;">#</th>
                        <th style="width: 27%;" class="name">العميل</th>
                        <th style="width: 16%;">الفاتورة</th>
                        <th style="width: 11%;">الدفعة</th>
                        <th style="width: 13%;">الاستحقاق</th>
                        <th style="width: 13%;">الحالة</th>
                        <th style="width: 15%;">المتبقي</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($dueInstallments as $inst)
                        <tr class="{{ $loop->even ? 'alt' : '' }}">
                            <td class="muted">{{ $loop->iteration }}</td>
                            <td class="name">
                                {{ $inst['customer_name'] }}
                                @if($inst['pending_rep_amount'] > 0)
                                    <br><span class="rep-note">تحصيل مندوب لم يُعتمد: {{ $money($inst['pending_rep_amount']) }}</span>
                                @endif
                            </td>
                            <td>{{ $inst['invoice_number'] ?? '-' }}</td>
                            <td>{{ $inst['label'] }}</td>
                            <td>{{ $date($inst['due_date']) }}</td>
                            <td class="{{ $inst['days_until_due'] < 0 ? 'overdue status-overdue' : 'due-soon status-soon' }}">{{ $dueStatus($inst['days_until_due']) }}</td>
                            <td class="money total">{{ $money($inst['remaining_amount']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="grand">
                        <td colspan="6" class="name">إجمالي المطلوب تحصيله</td>
                        <td class="money">{{ $money($totals['overdue_amount'] + $weekAmount($totals)) }}</td>
                    </tr>
                </tbody>
            </table>
        @endif
    @endif
</body>
</html>
