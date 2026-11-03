import { Component } from '@angular/core';
import { RouterModule } from '@angular/router';

@Component({
  selector: 'app-privacy',
  imports: [RouterModule],
  templateUrl: './privacy.component.html',
})
export class PrivacyComponent {
  public contactEmail = 'tymurbogach@gmail.com';
  public updatedAt = '3 de noviembre de 2026';
}
