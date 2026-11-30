import { Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';
import { Response, User } from '../interfaces/response.interface';

@Injectable({
  providedIn: 'root'
})
export class AuthService {
  private serverUrl: string = '';

  constructor(
    private http: HttpClient,
  ) {}

  checkField(field: string, data: string): Observable<Response<any>> {
    return this.http.post<Response<any>>(
      `${this.serverUrl}/api/auth/check/${field}`,
      { [field]: data }
    );
  }

  register(data: string): Observable<Response<any>> {
    return this.http.post<Response<any>>(`${this.serverUrl}/api/auth/register`, data);
  }

  login(data: string): Observable<Response<any>> {
    return this.http.post<Response<any>>(`${this.serverUrl}/api/auth/login`, data);
  }

  loginGoogle(): void {
    window.location.href = `${this.serverUrl}/auth/google`;
  }

  logout(): Observable<Response<any>> {
    return this.http.post<Response<any>>(`${this.serverUrl}/api/auth/logout`, {});
  }

  exchangeTokenFromCookie(): Observable<Response<string>> {
    return this.http.post<Response<string>>(
      `${this.serverUrl}/api/auth/token-from-cookie`,
      {},
      { withCredentials: true }
    );
  }

  profile(): Observable<Response<any>> {
    return this.http.get<Response<any>>(`${this.serverUrl}/api/user`);
  }

  changePassword(password: string, confirmation: string, currentPassword?: string): Observable<Response<any>> {
    const body: Record<string, string> = { password, password_confirmation: confirmation };
    if (currentPassword !== undefined) {
      body['current_password'] = currentPassword;
    }
    return this.http.post<Response<any>>(`${this.serverUrl}/api/user/password`, body);
  }

  updateAvatar(file: File): Observable<Response<User>> {
    const formData = new FormData();
    formData.append('avatar', file);
    
    return this.http.post<Response<User>>(
      `${this.serverUrl}/api/user/avatar`,
      formData
    );
  }
}
