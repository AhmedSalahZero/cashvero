<?php

namespace App\Http\Middleware;

use App\Models\Company;
use Closure;
use Illuminate\Http\Request;

/**
 * * عمليات خطاب الضمان في شركة مربوطة بأودو لازم مستخدمها يكون عنده
 * * بيانات أودو
 *
 * * من غير الشرط ده العملية كانت بتكمّل عندنا وبتتجاهل أودو من غير أي
 * * رسالة (hasOdooIntegrationCredentials بيرجع false للمستخدم ده). مثال :
 * * موظف مالوش أودو يلغي خطاب ، فالإلغاء يتسجل عندنا وقيد رد الغطاء
 * * مايروحش أودو ، والاتنين يختلفوا من غير ما حد يعرف
 *
 * * الشركة اللي مالهاش أودو أصلا بتشتغل عادي
 */
class RequireOdooUserForOdooCompanyLetterOfGuarantee
{
    public function handle(Request $request, Closure $next)
    {
        $company = $request->route('company');

        /**
         * * لو الـ binding لسه ماحصلش ، نجيب الشركة بالرقم بدل ما نعدّي الطلب
         */
        if (! $company instanceof Company && is_numeric($company)) {
            $company = Company::find($company);
        }

        if (! $company instanceof Company || ! $company->hasOdooCredentials() || $company->hasOdooIntegrationCredentials($request->user())) {
            return $next($request);
        }

        $message = __('Your account is not linked to Odoo, so this change can not be made. Please ask your admin to add your Odoo credentials');

        /**
         * * صفحات Vue (Inertia) مابتقراش JSON ، فبتاخد redirect و fail زي
         * * PreventLocalPartnerCreationForOdooCompanies. طلبات AJAX التانية
         * * (زي رفع ملف الـ import) بتستنى JSON ، فبتاخد نفس شكل رد "No
         * * Available Letter Of Guarantee Facility Found"
         */
        $isInertia = (bool) $request->header('X-Inertia');
        if (! $isInertia && ($request->ajax() || $request->expectsJson())) {
            return response()->json([
                'status' => false,
                'message' => $message,
            ]);
        }

        return redirect()->back()->with('fail', $message);
    }
}
