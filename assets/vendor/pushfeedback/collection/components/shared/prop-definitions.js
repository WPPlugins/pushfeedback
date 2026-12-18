/** Shared configuration for feedback-button and feedback-modal. */
export class FeedbackProps {
  constructor() {
    /**
     * Optional API key sent as `Authorization: Api-Key <key>` when reading v2
     * configuration and submitting feedback. For protected projects, use a
     * project-restricted key with `projects_read` and `feedback_create`. The
     * legacy `feedback:submit` and `feedback_submit` names remain submission
     * aliases. Anyone who can view the page can read this key and the project's
     * full settings. Intended for internal or access-controlled pages; keep
     * feedback-reading, analytics, and management permissions server-side.
     */
    this.apiKey = '';
    this.clickOutsideClose = true;
    this.customFont = false;
    this.emailAddress = '';
    this.historyClose = true;
    this.isEmailRequired = false;
    this.fetchData = true;
    this.hideEmail = false;
    this.hidePrivacyPolicy = true;
    this.hideRating = false;
    this.hideScreenshotButton = false;
    /** Let visitors scroll before capturing a screenshot. Embedded forms always show this step. */
    this.screenshotPositioning = true;
    this.modalPosition = 'center';
    this.project = '';
    this.ratingMode = 'thumbs';
    this.emailPlaceholder = 'Email address (optional)';
    this.errorMessage = 'Please try again later.';
    this.errorMessage401 = 'This project requires a valid API key to submit feedback. Check the api-key attribute.';
    this.errorMessage403 = 'This request is not allowed. Check the project URL and API key permissions.';
    this.footerText = '';
    this.messagePlaceholder = 'Share your thoughts...';
    this.modalTitle = 'Share your feedback';
    this.modalTitleError = 'Oops!';
    this.modalTitleSuccess = 'Thanks for your feedback!';
    this.privacyPolicyText = "I have read and expressly consent to the terms of the <a href='https://pushfeedback.com/privacy'>Privacy Policy</a>.";
    this.ratingPlaceholder = 'Was this page helpful?';
    this.ratingStarsPlaceholder = 'How would you rate this page?';
    this.sendButtonText = 'Send';
    this.successMessage = '';
    this.recaptchaText = 'This form is protected by reCAPTCHA and the Google <a href="https://policies.google.com/privacy" target="_blank" rel="noopener noreferrer">Privacy Policy</a> and <a href="https://policies.google.com/terms" target="_blank" rel="noopener noreferrer">Terms of Service</a> apply.';
    this.screenshotAttachedText = 'Screenshot attached';
    this.screenshotButtonText = 'Take a screenshot';
    this.screenshotTakingText = 'Taking screenshot...';
    /** Instruction shown while positioning the page for capture. */
    this.screenshotPositioningText = 'Scroll to the area you want to capture.';
    this.screenshotPositioningCaptureText = 'Capture';
    this.screenshotPositioningCancelText = 'Cancel';
    this.screenshotEditTextButtonText = 'Edit text';
    this.screenshotEditorTitle = 'Edit screenshot';
    this.screenshotEditorCancelText = 'Cancel';
    this.screenshotEditorSaveText = 'Save';
    this.screenshotSizeLabelText = 'Size:';
    this.screenshotBorderLabelText = 'Border:';
    this.screenshotEditTextPromptText = 'Edit text:';
    this.screenshotErrorGeneral = 'Failed to capture screenshot.';
    this.screenshotErrorPermission = 'Permission denied. Please allow screen sharing to take screenshots.';
    this.screenshotErrorNotSupported = 'Screen capture is not supported in this browser.';
    this.screenshotErrorNotFound = 'No screen sources available for capture.';
    this.screenshotErrorCancelled = 'Screenshot capture was cancelled.';
    this.screenshotErrorBrowserNotSupported = 'Your browser does not support screen capture. Please use a browser like Chrome, Firefox, or Safari on desktop.';
    this.screenshotErrorUnexpected = 'An unexpected error occurred. Please try again.';
  }
}
