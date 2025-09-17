<?php
if (!defined('ABSPATH')) exit;

/** Basic subject/body templates */
function fam_email_subject($template, $prod, $leadRow) {
  $company = $leadRow->company_name ?? '';
  switch ($template) {
    case 'hvac': return "HVAC solution for {$company}";
    case 'construction': return "Materials supply for {$company}";
    default: return "Proposal for {$company}";
  }
}
function fam_email_body($template, $prod, $leadRow, $useAI = 0) {
  $company = esc_html($leadRow->company_name ?? '');
  $name    = esc_html($leadRow->contact_name ?? 'there');
  $pname   = esc_html($prod->name ?? 'our product');
  $website = esc_url($leadRow->website ?? '');
  $body = "Hi {$name},<br><br>We supply <strong>{$pname}</strong> with relevant certifications. If this is relevant to {$company}, please reply and we can share specs and pricing.<br><br>Best regards,";
  if ($website) $body .= "<br><small>Ref: {$website}</small>";
  return $body;
}
