package pk.fintrack.app;

import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertTrue;

import org.junit.Test;

/** What may leave the phone (IM-07): only bank and wallet payments, never personal messages or codes. */
public class SmsFilterTest {
    @Test
    public void bankAndWalletPaymentsAreSent() {
        assertTrue(SmsFilter.shouldForward("JazzCash", "You have received Rs 1,500.00 from ALI RAZA. TID 0123"));
        assertTrue(SmsFilter.shouldForward("8558", "Rs 500.00 sent to Sara Malik. TID 0123456789"));
        assertTrue(SmsFilter.shouldForward("HBL", "Your HBL Debit Card was used for PKR 2,450.00 at FOODPANDA"));
        assertTrue(SmsFilter.shouldForward("Easypaisa", "You have successfully sent Rs.1,000 to Bilal"));
    }

    @Test
    public void otherWaysOfWritingTheAmountAreSent() {
        assertTrue(SmsFilter.shouldForward("8558", "PKR.2,000 transferred to ALI RAZA. TID 0123456789"));
        assertTrue(SmsFilter.shouldForward("UBL", "Funds transfer of PKR1000/- to A/C xxxx1234 successful"));
        assertTrue(SmsFilter.shouldForward("Meezan", "You have sent 1,500.00 PKR to SARA via Raast"));
        assertTrue(SmsFilter.shouldForward("Easypaisa", "Rs\u00a0750 sent to Bilal"));
        assertTrue(SmsFilter.shouldForward("BankAlfalah", "Amount Rs:12,000 debited from your account"));
    }

    @Test
    public void theReasonIsGivenWhenAnSmsStaysOnThePhone() {
        assertTrue(SmsFilter.skipReason("Zong", "Your package is active").startsWith("No amount"));
        assertTrue(SmsFilter.skipReason("HBL", "OTP 1234 for Rs 500").contains("code"));
        assertTrue(SmsFilter.skipReason("03001234567", "Rs 500 bhej do").startsWith("From a personal"));
    }

    @Test
    public void messagesFromPeopleStayOnThePhone() {
        assertFalse(SmsFilter.shouldForward("+923001234567", "Bhai Rs 500 bhej do"));
        assertFalse(SmsFilter.shouldForward("0300 1234567", "Rs 2000 de dena kal"));
        assertFalse(SmsFilter.shouldForward("Mom", "Beta khana kha liya?"));
    }

    @Test
    public void codesNeverLeaveThePhone() {
        assertFalse(SmsFilter.shouldForward("HBL", "Your OTP for transaction of Rs 5,000 is 123456"));
        assertFalse(SmsFilter.shouldForward("JazzCash", "Your MPIN for Rs 100 transfer is 4455"));
        assertFalse(SmsFilter.shouldForward("Meezan", "Verification code 778899 for PKR 9,000 payment"));
    }

    @Test
    public void safetyWarningsDoNotBlockPaymentsButRealCodesStayOnThePhone() {
        assertTrue(SmsFilter.shouldForward("JazzCash",
            "Rs 1,500 sent to Ali Raza. TID 12345678. Never share your PIN or OTP with anyone."));
        assertFalse(SmsFilter.shouldForward("JazzCash",
            "Your OTP for transaction of Rs 5,000 is 123456. Do not share."));
        assertFalse(SmsFilter.shouldForward("JazzCash",
            "OTP 1234 for Rs 500, do not share this OTP"));
        assertFalse(SmsFilter.shouldForward("JazzCash",
            "Rs 500 paid. Do not share OTP 123456 with anyone"));
    }

    @Test
    public void messagesWithoutAnAmountStayOnThePhone() {
        assertFalse(SmsFilter.shouldForward("Zong", "Dear customer your balance is low"));
        assertFalse(SmsFilter.shouldForward("JazzCash", ""));
    }
}
