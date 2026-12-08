import { Pipe, PipeTransform } from '@angular/core';

import { loanTypeLabel } from '@features/super-admin/data/models/lead.model';

/** `loan_against_property` → "Loan Against Property". */
@Pipe({ name: 'loanType', standalone: true })
export class LoanTypePipe implements PipeTransform {
  transform(value: string): string {
    return loanTypeLabel(value);
  }
}
