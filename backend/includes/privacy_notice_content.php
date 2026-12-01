<?php
/**
 * includes/privacy_notice_content.php
 *
 * The Privacy Notice text (RA 10173), as an HTML fragment. It is shown in
 * the sign-up modal (signup.php) and on the stand-alone page
 * (privacy-notice.php), so both always show the same wording.
 *
 * If you change this text materially, bump PRIVACY_NOTICE_VERSION in
 * includes/privacy.php so new consents are tied to the new version.
 */
require_once __DIR__ . '/privacy.php';
$__dpo = privacy_dpo_contact();
$__e = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<div class="privacy-notice">
  <p class="text-muted small mb-3">
    Version <?= $__e(PRIVACY_NOTICE_VERSION) ?> &middot; Effective <?= $__e(PRIVACY_NOTICE_EFFECTIVE) ?>
  </p>

  <p>
    City College of Tagaytay (&ldquo;CCT&rdquo;, &ldquo;we&rdquo;, &ldquo;us&rdquo;) is the personal information
    controller of the <strong>Digital Capstone/Thesis Repository</strong>. We respect your privacy and process
    your personal information in accordance with the <strong>Data Privacy Act of 2012 (Republic Act No. 10173)</strong>,
    its Implementing Rules and Regulations, and issuances of the National Privacy Commission (NPC), following the
    principles of transparency, legitimate purpose, and proportionality.
  </p>

  <h6 class="mt-4">1. Personal information we collect</h6>
  <ul>
    <li><strong>When you sign up:</strong> first name, middle name (optional), last name, email address, username,
        password, role (Student or Research Coordinator), and department (for Research Coordinators).
        Your password is stored only as a one-way hash and can never be read by anyone, including administrators.</li>
    <li><strong>When the Research Head creates a staff account:</strong> the details above, plus contact number and an
        optional profile photo.</li>
    <li><strong>Automatically, while you use the system:</strong> the date, time and IP address of your sign-up and
        consent; records of actions you take (such as signing in, uploading, editing or viewing research records)
        kept in activity and view logs for security and audit purposes.</li>
  </ul>
  <p>We do <strong>not</strong> ask for sensitive personal information (such as government-issued ID numbers,
     health, religious or political information) to create an account.</p>

  <h6 class="mt-4">2. Why we collect it (purpose)</h6>
  <ul>
    <li>To create, verify (by email) and manage your account, and to let you sign in securely;</li>
    <li>To give you access to features based on your role and department;</li>
    <li>To identify who uploaded, edited or reviewed research records, and to keep an audit trail;</li>
    <li>To protect the system against unauthorized access and misuse;</li>
    <li>To send you account-related messages (verification, password reset, approval notices);</li>
    <li>To produce statistical reports, in which individuals are not identified.</li>
  </ul>
  <p>Your information will <strong>not</strong> be used for marketing and will <strong>not</strong> be sold.</p>

  <h6 class="mt-4">3. Legal basis</h6>
  <p>
    We process your personal information based on your <strong>consent</strong> (Sec. 12(a), RA 10173), which you
    give by ticking the consent box when creating your account, and, where applicable, as necessary for CCT to carry
    out its mandate as a public educational institution (Sec. 12(e)).
  </p>

  <h6 class="mt-4">4. Who can access it</h6>
  <ul>
    <li>Only authorized CCT personnel, according to their role: the Research Head, the Research Coordinator of your
        department, and the system administrator.</li>
    <li>Verification and notification emails are delivered through the email service used by the College.</li>
    <li>We will not disclose your personal information to other third parties unless you consent or when required by
        law, court order, or a lawful request of a government authority.</li>
    <li>Your email address, username and contact number are never displayed publicly. Research records (title,
        authors, adviser, abstract) published in the repository are governed by CCT&rsquo;s research policies.</li>
  </ul>

  <h6 class="mt-4">5. How we protect it</h6>
  <p>
    We apply organizational, physical and technical security measures (Sec. 20, RA 10173), including hashed passwords,
    role-based access control, email verification, protection against cross-site request forgery, limits on repeated
    sign-up and login attempts, activity logging, and restricted access to database backups.
  </p>

  <h6 class="mt-4">6. How long we keep it</h6>
  <p>
    We keep your personal information while your account is active, and afterwards only for as long as necessary for
    the purposes above or as required by CCT&rsquo;s records-retention policies and applicable law. It is then securely
    deleted or anonymized.
  </p>

  <h6 class="mt-4">7. Your rights as a data subject</h6>
  <p>Under Sections 16 to 18 of RA 10173, you have the right to:</p>
  <ul>
    <li><strong>be informed</strong> whether and how your personal information is processed;</li>
    <li><strong>access</strong> your personal information;</li>
    <li><strong>object</strong> to processing and <strong>withdraw your consent</strong> at any time;</li>
    <li><strong>correct</strong> (rectify) inaccurate or outdated information;</li>
    <li><strong>erasure or blocking</strong> of information that is unlawfully obtained, outdated, or no longer necessary;</li>
    <li><strong>data portability</strong> &mdash; obtain a copy of your information in an electronic, commonly used format;</li>
    <li><strong>be indemnified</strong> for damages due to inaccurate, incomplete, outdated, false, unlawfully obtained or
        unauthorized use of your personal information; and</li>
    <li><strong>file a complaint</strong> with the National Privacy Commission.</li>
  </ul>
  <p>
    Withdrawing consent does not affect processing done before the withdrawal. Because an account cannot work without
    this information, withdrawing consent will lead to the deactivation of your account.
  </p>

  <h6 class="mt-4">8. Contact us</h6>
  <p class="mb-1">For questions, requests, or concerns about your personal information, contact:</p>
  <p class="mb-3">
    <strong><?= $__e($__dpo['name']) ?></strong><br>
    <?= $__e($__dpo['office']) ?><br>
    Email: <a href="mailto:<?= $__e($__dpo['email']) ?>"><?= $__e($__dpo['email']) ?></a>
  </p>
  <p class="mb-0">
    You may also reach the National Privacy Commission at
    <a href="https://www.privacy.gov.ph" target="_blank" rel="noopener">www.privacy.gov.ph</a>.
  </p>
</div>
