# Rentals

Rentals are saved in UTC and priced on the yard's wall clock
(`RentalPricer::wallClock`), so weekends, free Sundays and days across a
clock change come out as the customer sees them.

| Feature                                                     | Screens         | Code                                |
| ----------------------------------------------------------- | --------------- | ----------------------------------- |
| Fleet, units, availability calendar, no double booking      | Rentals         | `Availability`, `ReserveRental`     |
| Cheapest mix of hour/day/week/month rates; free Sunday rule | Rental quote    | `RentalPricer`, `RentalEstimator`   |
| Agreements signed in person or from a link                  | Rental page     | `PrepareAgreement`, `SignAgreement` |
| Check-out/check-in with hour meter and inspection           | Rental page     | `CheckOutRental`, `CheckInRental`   |
| Service intervals that lock units out                       | Maintenance     | `Maintenance`                       |
| Deposits and payments                                       | Rental payments | `app/Rentals/Payments`              |
| Online booking                                              | `/book/{yard}`  | `Rentals/BookingController`         |
| Reminder texts and emails                                   | (scheduled)     | `yardrunner:rentals:remind`         |

**Changes after signing.** `AgreementChanges` compares a signed agreement's
summary with the rental while it can still be edited. The rental page and the
check-out screen warn, and staff choose: a new agreement to sign (the signed
one stays), or keep the signature (`rental_agreements.kept_summary`, logged).
Nothing is blocked.

**Double booking.** `SaveRental` and `ReserveRental` check every unit inside
the transaction that saves the booking, with the units locked
(`ReserveRental::guardUnits`).
