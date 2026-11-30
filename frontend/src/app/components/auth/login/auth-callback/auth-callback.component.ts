import { Component, OnInit } from '@angular/core';
import { Router } from '@angular/router';

import { AuthService } from '../../../../services/auth.service';
import { DialogService } from '../../../../services/dialog.service';
import { SpinnerComponent } from '../../../utilities/spinner/spinner.component';
import { Response } from '../../../../interfaces/response.interface';

@Component({
  selector: 'app-auth-callback',
  imports: [SpinnerComponent],
  templateUrl: './auth-callback.component.html',
  styleUrl: './auth-callback.component.css'
})
export class AuthCallbackComponent implements OnInit {
  constructor(
    private router: Router,
    private authService: AuthService,
    private dialogService: DialogService,
  ) {}

  ngOnInit() {
    this.authService.exchangeTokenFromCookie().subscribe({
      next: (response) => {
        if (response?.data) {
          localStorage.setItem('authToken', response.data);
          this.authService.profile().subscribe((userResp: Response<any>) => {
            if (userResp.success && userResp.data?.must_set_password) {
              this.dialogService.changePassword({ requireCurrentPassword: false }).then((res) => {
                if (res.success && res.data) {
                  this.authService.changePassword(res.data.password, res.data.confirmation).subscribe({
                    error: () => {
                      this.dialogService.error('No se pudo fijar la contraseña');
                    }
                  });
                }
              });
            }
          });
          this.router.navigate(['/dashboard']);
        } else {
          this.router.navigate(['/auth/login']);
        }
      },
      error: () => {
        this.router.navigate(['/auth/login']);
      }
    });
  }
}
