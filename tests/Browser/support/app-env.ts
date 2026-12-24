/** Stand-ins for the outside services, and nothing sent for real. */
export const appEnv = {
    MAIL_MAILER: 'log',
    QUEUE_CONNECTION: 'sync',
    YARDRUNNER_BILLING_DRIVER: 'fake',
    YARDRUNNER_DEMO: 'true',
    YARDRUNNER_FLAT_TAX_RATE: '0.13',
    YARDRUNNER_PAYMENTS_DRIVER: 'fake',
    YARDRUNNER_SMS_DRIVER: 'log',
    YARDRUNNER_TAX_DRIVER: 'flat',
};
