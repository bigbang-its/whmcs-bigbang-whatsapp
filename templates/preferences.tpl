{* WhatsApp notification choices of the signed-in client. Plain markup, so it fits any theme. *}
<div{if $bbwa_ar} dir="rtl"{/if}>
{if $bbwa_saved}
<div class="alert alert-success">{if $bbwa_ar}تم حفظ تفضيلاتك.{else}Your WhatsApp preferences were saved.{/if}</div>
{/if}
{if $bbwa_prefs}
<div class="card mb-4 panel panel-default">
  <div class="card-body panel-body">
    <h3 class="card-title" style="margin-top:0">{if $bbwa_ar}إشعارات واتساب{else}WhatsApp notifications{/if}</h3>
    <p class="text-muted">
      {if $bbwa_unreachable}
        {if $bbwa_ar}الرقم المحفوظ في حسابك لا يستطيع استلام رسائل واتساب منّا. أضِف رقمك المستخدم على واتساب في <a href="clientarea.php?action=details">بيانات حسابك</a>.{else}The number saved on your account cannot receive our WhatsApp messages. Please add the number you use on WhatsApp in your <a href="clientarea.php?action=details">account details</a>.{/if}
      {elseif $bbwa_number}
        {if $bbwa_ar}اختر الرسائل التي تريد استلامها على <strong dir="ltr">{$bbwa_number}</strong>. لتغيير الرقم عدّل <a href="clientarea.php?action=details">بيانات حسابك</a>.{else}Choose which messages you want to receive on <strong dir="ltr">{$bbwa_number}</strong>. To change the number, edit your <a href="clientarea.php?action=details">account details</a>.{/if}
      {else}
        {if $bbwa_ar}لا يوجد رقم في حسابك. أضِفه في <a href="clientarea.php?action=details">بيانات حسابك</a>.{else}There is no phone number on your account yet. Add one in your <a href="clientarea.php?action=details">account details</a>.{/if}
      {/if}
    </p>
    <form method="post" action="index.php?m=bigbang_whatsapp">
      <input type="hidden" name="token" value="{$bbwa_token}">
      <p><label><input type="checkbox" name="wa_enabled" value="1" id="bbwa-master"{if $bbwa_prefs.wa_enabled} checked{/if}> <strong>{if $bbwa_ar}استلام رسائل واتساب{else}Receive WhatsApp messages{/if}</strong></label>
      <br><small class="text-muted">{if $bbwa_ar}أوقفه لإيقاف كل الرسائل{else}Turn it off to stop every message{/if}</small></p>
      <div id="bbwa-types" style="padding:0 20px">
        <p><label><input type="checkbox" name="invoice_wa" value="1"{if $bbwa_prefs.invoice_wa} checked{/if}> {if $bbwa_ar}الفواتير والدفع{else}Invoices &amp; payments{/if}</label></p>
        <p><label><input type="checkbox" name="renewal_wa" value="1"{if $bbwa_prefs.renewal_wa} checked{/if}> {if $bbwa_ar}تجديد النطاقات والخدمات{else}Domain &amp; service renewals{/if}</label></p>
        <p><label><input type="checkbox" name="support_wa" value="1"{if $bbwa_prefs.support_wa} checked{/if}> {if $bbwa_ar}رسائل الدعم{else}Support updates{/if}</label></p>
        <p><label><input type="checkbox" name="marketing_wa" value="1"{if $bbwa_prefs.marketing_wa} checked{/if}> {if $bbwa_ar}العروض والأخبار{else}Offers &amp; news{/if}</label></p>
      </div>
      <button type="submit" class="btn btn-primary">{if $bbwa_ar}حفظ{else}Save{/if}</button>
    </form>
  </div>
</div>
<script>
(function () {
  var m = document.getElementById('bbwa-master'), b = document.getElementById('bbwa-types');
  function s() { b.style.opacity = m.checked ? '1' : '0.45'; b.style.pointerEvents = m.checked ? '' : 'none'; }
  m.addEventListener('change', s); s();
})();
</script>
{/if}
</div>
